<?php
/** Source contract for the consolidated Enrolment administration workspace. */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($expect): void {
    foreach ($needles as $needle) $expect(str_contains($source, $needle), $message . ': ' . $needle);
};
$notContains = static function (string $source, array $needles, string $message) use ($expect): void {
    foreach ($needles as $needle) $expect(!str_contains($source, $needle), $message . ': ' . $needle);
};

$shell = $read('src/Admin/Controller/AdminShellController.php');
$menu = $read('src/Admin/Controller/Menu.php');
$controller = $read('src/Admin/Controller/EnrolmentWorkspaceController.php');
$view = $read('src/Admin/View/EnrolmentWorkspaceView.php');
$readService = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$manual = $read('src/Core/Application/AdministratorBookingMatchService.php');
$deliveryRepo = $read('src/Core/Infrastructure/Repository/BookingTeacherDeliveryRepository.php');
$intro = $read('src/Core/Application/AdministratorIntroBookingService.php');
$import = $read('src/Core/Application/HistoricalEnrolmentImportService.php');
$postIntro = $read('src/Core/Application/PostIntroNotificationAdministrationService.php');
$response = $read('src/Core/Application/BookingTeacherResponseService.php');
$responseRepo = $read('src/Core/Infrastructure/Repository/BookingTeacherResponseRepository.php');
$journey = $read('src/Core/Application/BookingJourneyReadService.php');
$decline = $read('src/Core/Application/DeclineBookingRequestService.php');
$skip = $read('src/Core/Application/SkipIntroBookingService.php');
$conversion = $read('src/Core/Application/EnrolmentConversionService.php');
$conversionRepo = $read('src/Core/Infrastructure/Repository/EnrolmentConversionRepository.php');
$css = $read('src/Admin/Assets/admin.css');
$bootstrap = $read('delnavazan-platform.php');
$worker = $read('src/Integrations/BookingStudentNotificationWorker.php');
$allocationRepo = $read('src/Core/Infrastructure/Repository/BookingAllocationRepository.php');
$adminJs = $read('src/Admin/Assets/admin.js');

$expect(1 === preg_match_all("/\\['Enrolments', 'dzn-academy'/", $shell), 'Enrolments must expose the consolidated Enrolments tab as its one primary destination.');
$expect(!str_contains($shell, 'dzn-enrolment-desk'), 'The retired Enrolment desk destination must be gone.');
$expect(!str_contains($shell, "['Courses & instruments', 'dzn-catalogue-workspace'"), 'The visible catalogue subtab must be removed.');
$contains($shell, array(
    "['Enrolments', 'dzn-academy', Menu::ENROLMENT_WORKSPACE_CAP]",
    "'dzn-catalogue-workspace' => 'enrolments'",
), 'Catalogue management must remain under Enrolments, not Settings → General.');
$general = $read('src/Admin/Controller/GeneralSettingsController.php');
$notContains($general, array('dzn-catalogue-workspace', 'Open courses and instruments'), 'General must not own catalogue management.');
$notContains($shell, array("['Classes & Schedules'", "['Attendance & Post-intro'", "['Bookings & Enrolments'"), 'The former Enrolment sub-tabs must be gone.');
$contains($menu, array(
    "['Booking requests', 'dzn_view_booking_requests', 'dzn-booking-requests'",
    "['Class admin', 'dzn_manage_booking_request_coordination', 'dzn-booking-request-coordination'",
    "['Enrolments', 'dzn_manage_enrolments', 'dzn-enrolment'",
    "['Terms', 'dzn_manage_terms', 'dzn-term'",
    "['Classes', 'dzn_manage_lessons', 'dzn-lesson'",
    "['Attendance review', 'dzn_manage_canonical_attendance_review', 'dzn-attendance-review'",
    "['Courses', 'dzn_manage_courses', 'dzn-course'",
    "['Instruments', 'dzn_manage_courses', 'dzn-instrument'",
), 'Every protected legacy route and its original capability must remain registered.');
$retired = $read('src/Admin/Controller/RetiredScreen.php');
$contains($menu, array(
    'RetiredScreen::retires($slug)',
    'add_submenu_page(null, $label, $label, $capability, $slug, $callback)',
), 'A retired screen keeps its route but leaves the menu.');
$contains($retired, array(
    "'dzn-enrolment'",
    "'dzn-term'", "'dzn-enrolment-workspace'",
    "'dzn-course'", "'dzn-instrument'", "'dzn-catalogue-workspace'",
    "'dzn-exception'", "'dzn-academy-dashboard'",
    'public static function retires(',
    'public static function notice(',
), 'Retired screens must name the workspace that owns their work.');
$notContains($retired, array("'dzn-enrolment-desk'"), 'The retired Enrolment desk must not remain as a redirect target.');
$notContains($retired, array("'dzn-lesson'", "'dzn-student'"), 'The classes screen and the student directory are not retired.');
$contains($bootstrap, array('EnrolmentWorkspaceController::register()', 'MeetAdministratorJoinController::register()'), 'The workspace and administrator classroom boundaries must be registered.');

$contains($view, array(
    'public static function dashboard(',
    'Create standard class',
    'Open Class admin',
    'Post-intro survey results',
    'History',
    'Requested times',
    'Country / timezone',
    'Teacher response',
    'Match attempts',
    'Prior booking history',
    'Notification evidence',
    'Sent to transport',
    'Delivered',
    'click status unavailable',
    'Manual Teacher match',
    'Shared class action component',
    'Open administrator classroom',
    'Copy student portal link',
    'Copy teacher portal link',
    'Open backup Google Meet',
    'Attendance evidence',
    'Confirm attended',
    'Converted',
    'Awaiting decision or payment',
    'Did not convert',
    'Excluded / reviewed separately',
    'Diagnostics',
), 'The workspace must expose the required facts, states and actions.');
$contains($view, array(
    'dzn-case-nav',
    'dzn-case-nav__next',
    'class="dzn-eyebrow">Next action',
    'id="dzn-case-facts"',
    'id="dzn-case-next"',
    'id="dzn-case-actions"',
    'id="dzn-case-timeline"',
    'class="dzn-case-more"',
), 'A case must show its single next action and a jump list above the record, and collapse history.');
$notContains($view, array('A clicked link proves attendance', 'outbox proves delivery'), 'The workspace must not imply delivery or attendance from weak evidence.');
$notContains($view, array('nav-tab-wrapper', 'dzn-enrolment__tabs', "\$tabs['new']", "\$tabs['review']", "\$tabs['enrolled']"), 'Enrolment must not render or keep sub-tabs.');
$expect(!is_file($root . '/src/Admin/View/EnrolmentDeskView.php') && !is_file($root . '/src/Admin/View/EnrolmentOverviewView.php') && !is_file($root . '/src/Admin/Controller/EnrolmentDeskController.php'), 'The retired Enrolment desk and overview screens must be deleted.');
$courseSettings = $read('src/Admin/View/CourseSettingsView.php');
$contains($courseSettings, array(
    'Public offer',
    'Offered instruments',
    'function instruments(',
    'dzn-enrolment__section',
), 'The offered instruments panel must live on the dedicated Settings → Courses tab.');
$notContains($view, array(
    'EnrolmentOverviewView::instruments(',
    'Offered instruments',
), 'The offered instruments panel must not be rendered on the Enrolment surfaces.');
$academyView = $read('src/Admin/View/AcademyTabView.php');
$contains($academyView, array(
    'Create intro',
    'Create class',
    'Create Enrolment',
    'Create instrument',
    'Enrolments',
), 'The Enrolments tab must expose the consolidated operator entry points without reimplementing their commands.');
$contains($view, array('Open Class admin'), 'The Enrolment workspace must retain the Class admin entry point.');
$contains($view, array(
    'Open Enrolments',
    "admin_url('admin.php?page=dzn-academy')",
    'dzn-enrolment__pointer',
), 'The workspace pointer must open the consolidated Enrolments tab.');
$contains($controller, array('create_standard_class', 'term_assignment', 'legacy_phase1', 'LessonService', 'LessonScheduleService', "requireCap('dzn_manage_canonical_lesson_schedules')"), 'Manual standard class creation must support canonical and historical Enrolments through their owning authorities.');
$contains($readService, array("'legacy_phase1' record_model", 'record_model', 'assignment_id'), 'Enrolment options must expose both canonical and historical Enrolments for manual class allocation.');
$contains($css, array(
    '.dzn-enrolment-snapshot',
    '.dzn-snapshot-stat--danger',
    '.dzn-unified-table',
    '.dzn-unified-row--intro',
    '.dzn-unified-row.is-attention',
    '.dzn-task-chip--danger',
), 'The Enrolment landing must style the snapshot, attention queue and task chips.');

$contains($manual, array(
    "CAPABILITY = 'dzn_manage_booking_request_coordination'",
    "ASSENT_CAPABILITY = 'dzn_manage_teacher_availability_assent'",
    'Resolve the student identity before confirming a Teacher match',
    '->overlapping($teacherId, $start, $occupiedEnd, 0, $requestId)',
    'CanonicalContinuationCapacityAuthority::assertNoActiveHold',
    'availability_override',
    'agreement_reference_digest',
    'booking_request.manual_teacher_match',
    'administratorConfirmDelivery',
), 'Manual match must bypass only the availability preference and record an audited explicit override.');
$contains($deliveryRepo, array('public function reassignTerminal(', "d.state IN ('expired','declined','capacity_lost')", "o.state='superseded'", "reason_code='administrator_agreement'"), 'A terminal delivery without a confirmation must be repointable by the authorised manual-match path.');
$contains($manual, array('if ($confirmation) throw', "array('expired', 'declined', 'capacity_lost')", 'reassignTerminal('), 'Manual match must refuse only a live confirmation, not a stale expired delivery with no confirmation.');
$contains($response, array('public function administratorConfirmDelivery', 'pending_projection', 'insertConfirmation', 'insertNotification'), 'Administrator match must reuse the same confirmation and notification state as the Teacher path.');
$contains($response, array(
    'public function administratorTotalOverrideConfirmDelivery',
    'bool $totalOverride=false',
    '!$totalOverride&&$this->repository->studentOccupancyConflicts',
    '!$totalOverride&&$this->repository->teacherOccupancyConflicts',
    'booking_request.total_scheduling_override',
    'administrator_total_override',
), 'The total override must bypass only the named scheduling checks, remain capability-gated and record an audit event.');
$contains($responseRepo, array('teacherForOverride(', 'appendRequestedTime(', 'reassignDeliveryForOverride(', 'retireActiveOfferForRequest('), 'The override needs explicit storage for a new requested time, delivery reassignment and offer retirement.');
$contains($controller, array("case 'total_override_intro':", "dzn_override_canonical_lesson_schedule_availability", "override_ack", "override_local_date"), 'The override command must require the high-trust schedule capability and the explicit acknowledgement.');
$contains($readService, array('public function overrideTeacherOptions('), 'The override picker must read active Teachers without requiring unrelated directory capabilities.');
$contains($view, array('totalOverrideForm(', 'overrideTeacherOptions(', 'Total scheduling override', 'total_override_intro', 'override_ack', 'override_local_date', 'override_local_start_time', 'override_schedule_timezone'), 'The case view must expose the simple Teacher + date/time total override form.');
$contains($view, array("input('override_schedule_timezone', 'Local timezone', 'text', \$timezone, true", 'default is the Student request timezone'), 'The override timezone must accept the Student request timezone (for example Asia/Tehran), not only the standard service-area options.');
$contains($journey, array('public function status(', 'public const STATUSES', "'needs_review' => array('Needs review', 'danger')", "'awaiting_teacher' => array('Waiting for teacher', 'gold')"), 'One journey-status read model must define the shared vocabulary and one primary action per status.');
$contains($journey, array('public static function statusForStage(', "default => 'needs_review'", "'teacher_match', 'teacher_agreed' => 'awaiting_teacher'"), 'The queue must map legacy stage keys onto the same status vocabulary without a per-row query, and an unknown stage must read needs_review rather than new');
$contains($readService, array("statusForStage((string) \$case['stage_key'])", "'status_key'", "'status_label'", "'status_tone'"), 'The Enrolment queue rows must carry the shared status label and tone.');
$contains($view, array('BookingJourneyReadService', 'primaryJourneyAction(', 'dzn-journey-status', 'More actions', "esc_attr((string) \$journey['status_tone'])", '$primaryOperation', 'This request is closed; review the history below.'), 'The case page must render the single journey status, keep one primary action and hide inapplicable forms for closed requests.');
$contains($decline, array('public function decline(', "'resolution_state' => 'declined'", "'booking_request.declined'", "'booking_declined'", 'invalidateRecordedForCaseRetirement'), 'Declining a request must close the booking request, retire offers/notifications, close the case and invalidate assents in one audited command.');
$contains($controller, array("case 'decline_request':", "dzn_manage_booking_request_coordination", 'Student archiving remains a separate action.'), 'The decline command must be capability-gated and keep student archiving separate.');
$contains($view, array('declineRequestForm(', 'Decline this request', "'decline_request'"), 'The case page must expose the single audited decline action.');
$contains($skip, array('public function skip(', "'booking_request.skip_intro'", "'reason_digest'"), 'Skip intro must be one audited decision and change no other records.');
$contains($conversion, array('intro_not_completed', 'introCompletedForBooking('), 'Enrolment conversion must refuse while the intro is incomplete and read the ordering guard from the booking journey.');
$contains($conversionRepo, array('public function introCompletedForBooking(', 'booking_request.skip_intro', "outcome='delivered'"), 'The conversion guard must accept a delivered outcome or an audited skip-intro decision.');
$contains($response, array('acceptedArrangementForRequest(', 'Confirm the arrangement override before creating the intro.', 'arrangement_guard'), 'The total override must refuse when an accepted arrangement exists without an explicit acknowledgement.');
$contains($controller, array("case 'skip_intro':", 'Skip-intro recorded'), 'The skip-intro command must be dispatched through the workspace controller.');
$contains($view, array('skipIntroForm(', 'Skip the intro', 'arrangement_ack', "'skip_intro'"), 'The case page must expose the skip-intro decision and the arrangement acknowledgement on the override.');
$contains($readService, array('public function reconciliationReport(', "'arrangement_without_intro'", "'closed_case_open_request'", "'enrolment_without_intro'", "'expired_delivery_without_confirmation'"), 'A read-only reconciliation report must enumerate every mixed-state class without mutating records.');
$contains($view, array('reconciliationPanel(', 'Reconciliation report'), 'The Enrolment workspace must render the reconciliation report.');
$contains($controller, array("=== 'reconciliation')"), 'The workspace controller must route the reconciliation report view.');
$contains($intro, array(
    'BookingRequestSubmissionService',
    'StudentIdentityResolutionService',
    'resolveExisting',
    '$this->match->confirm(',
    'The Student needs a verified email, phone, country, city and timezone',
    'The Teacher already has a class at that time',
), 'Guided introductory booking must reuse canonical intake, identity and match authorities and preview conflicts.');
$contains($controller, array(
    'create_standard_class',
    'CanonicalLessonAuthorityService',
    'class_reschedule',
    'class_change_teacher',
    'class_cancel',
    'class_complete',
    'class_delivery',
    'class_attendance',
    'resend_payment_link',
    'send_reminder',
    'import_commit',
), 'The contextual controller must implement the requested class, attendance and post-intro actions.');
// The historical-import UI is retired: legacy students are resolved and an imported unpaid Term
// could never be settled (OPS-13). The controller handler and the service stay in place as dormant
// infrastructure, so a future reactivation does not need a rewrite; only the operator surface is gone.
if (str_contains($view, 'Import existing enrolment')) throw new RuntimeException('The retired historical-import panel must not return to the operator surface');
if (str_contains($view, 'dzn-import-enrolment')) throw new RuntimeException('The retired historical-import anchor must not return to the operator surface');
if (!is_file($root . '/src/Core/Application/HistoricalEnrolmentImportService.php')) throw new RuntimeException('The historical import service must remain available as dormant infrastructure');
if (!str_contains($controller, "case 'import_commit':")) throw new RuntimeException('The historical import handler must remain available for a future reactivation');
// A legacy Term's payment_state is an operator-recorded claim, not verified money (OPS-25). It is
// never summed by finance; the label must say so, and canonical Terms stay not_applicable.
$screen = $read('src/Admin/Controller/ScreenController.php');
if (!str_contains($screen, 'Claimed payment state (recorded claim, not verified by finance)')) throw new RuntimeException('The legacy payment state must be labelled as a claim, not verified money');
// The admin time control must accept any minute the domain accepts (OPS-14).
if (!str_contains($view, "input type=\"time\" name=\"")) throw new RuntimeException('The admin time control must be a native time input');
if (str_contains($view, 'for ($minute = 0; $minute < 24 * 60; $minute += 15)')) throw new RuntimeException('The admin time control must not narrow the domain to a 15-minute list');
$canonicalTerm = $read('src/Core/Application/CanonicalTermAuthorityService.php');
if (!str_contains($canonicalTerm, "'payment_state'=>'not_applicable'")) throw new RuntimeException('Canonical Terms must never carry an operator payment state');
$contains($readService, array(
    'public function enrolmentQueue(',
    'public function enrolmentSnapshot(',
    'public function surveyInsights(',
    'public function enrolmentOptions(',
    "r.lifecycle_status<>'submitted'",
    'canonical_continuation_reservations',
    'Payment stays open for five weeks after the introductory lesson ends',
    'next weekly class after payment',
    'notificationCategory',
    'conversionClassification',
    'canonical_attendance_evidence',
    'lesson_schedule_versions',
    'canonical_lesson_schedule_versions',
), 'The read projection must separate history, expose evidence, hold expiry and conversion reasons.');
$contains($import, array(
    "ATTENDANCE_STATES = array('historical_status_unknown', 'evidence_provided')",
    'Past attendance is recorded as historical status unknown; no past lesson will be marked attended.',
    'Historical payment is recorded as unknown',
    'An active imported or legacy Enrolment already exists',
    'historical_enrolment_import',
    'LessonService',
    'LessonScheduleService',
    'TermService',
    'idempotency key',
), 'Import must be evidence-bounded, duplicate-checked, idempotent and represent the running course as future classes.');
$contains($postIntro, array(
    "CAPABILITY = 'dzn_manage_post_intro_automation'",
    "'prepared', 'checkout_pending', 'payment_received'",
    'student_action_at',
    'Verified payment already exists',
    'Delivery is not confirmed until transport evidence exists',
), 'Post-intro sends must be policy-bounded, idempotent and must not claim delivery.');
$contains($postIntro, array(
    '$this->repository->begin()',
    '$this->repository->commit()',
    '$this->repository->rollback()',
    'private function replay(',
    'private function recordCommand(',
    'notification_action_duplicate_command',
    'notification_action_idempotency_conflict',
    'notification_action_idempotency_key_required',
    "'replayed' => true",
    "'result_state' => 'already_queued'",
    "'legacy' => true",
    '$this->repository->requeueNotification($notificationId, $now);',
), 'Post-intro resend and reminder commands must be transactional and idempotent with stable replay responses.');
$contains($postIntro, array(
    'preparationByBooking($bookingRequestId, $lock)',
    "notificationForBookingKind(\$bookingRequestId, 'post_intro_invitation', true)",
    "notificationForBookingKind(\$bookingRequestId, 'post_intro_reminder', true)",
    'confirmationByBooking($bookingRequestId, true)',
    'purchaseForOfferChecked((int) $prep->offer_id, $lock)',
), 'Post-intro admin commands must lock preparation, notification, purchase and confirmation rows inside the transaction.');
$repositoryForAdmin = $read('src/Core/Infrastructure/Repository/PostIntroRepository.php');
$contains($repositoryForAdmin, array(
    'SET TRANSACTION ISOLATION LEVEL READ COMMITTED',
    "post_intro_transaction_start_failed",
    "post_intro_transaction_commit_failed",
    'function confirmationByBooking(int $bookingRequestId, bool $lock = false)',
    'function notificationForBookingKind(int $bookingRequestId, string $kind, bool $lock = false)',
    'function purchaseForOffer(int $offerId, bool $lock = false)',
    'function purchaseForOfferChecked(int $offerId, bool $lock = false)',
    "(\$lock ? ' FOR UPDATE' : '')",
    "\$result = \$wpdb->query(\$prepared);",
    "if (\$result === false || (string) \$wpdb->last_error !== '')",
    "post_intro_purchase_lookup_failed",
    'preparationByBooking(int $bookingRequestId, bool $lock = false)',
), 'Post-intro repository reads used by admin commands must support checked READ COMMITTED transactions and row locks.');
$operatorCopy = $read('src/Admin/OperatorRefusalCopy.php');
$contains($operatorCopy, array(
    "'notification_action_idempotency_key_required'",
    "'notification_action_idempotency_conflict'",
    "'notification_ambiguity_review_required'",
    "'post_intro_transaction_start_failed'",
    "'post_intro_transaction_commit_failed'",
    "'post_intro_purchase_lookup_failed'",
), 'New post-intro command refusal codes must have operator sentences.');
$contains($worker, array("post_intro_reminder", 'Reminder: complete your Delnavazan enrolment'), 'The notification worker must understand the distinct reminder kind.');
$contains($readService, array('pendingDelivery(', "d.state='pending_request'", "'Awaiting teacher response'", "'Monitor the Teacher response'", "'Awaiting coordination'"), 'The workspace must show the pending Teacher delivery as a real match, not as an unselected Teacher.');
$contains($readService, array(
    "'intros_new'",
    "'intros_new_aging'",
    "'intros_new_urgent'",
    'first_start',
    'NOT EXISTS (SELECT 1 FROM {$this->p}coordination_cases',
), 'The Enrolment snapshot must count new requests and classify their age/priority.');
$expect(!str_contains($academyView, 'dzn-enrolment-snapshot'), 'The deleted Enrolment overview snapshot must not be silently resurrected inside the Enrolments tab.');
$contains($allocationRepo, array('public function offerSummaries(', 'offered_teacher_count', 'COUNT(DISTINCT teacher_id)', 'response_deadline_at'), 'Offer summaries must expose the authoritative deadline and distinct Teachers already offered.');
$contains($readService, array('offerSummaryUnavailable', "catch (\\Throwable \$error)", 'Delnavazan offer summary', 'Delnavazan intro teacher responses', 'Delnavazan enrolment snapshot'), 'Optional offer evidence must fail closed without taking the Enrolment or Overview screen down.');
$expect(!str_contains($readService, "static fn(int \$id): bool => \$id > 0 && !array_key_exists(\$id, \$this->offerSummaryCache)"), 'The offer-summary cache filter must not be a static closure using $this.');
$contains($view, array('Offer evidence could not be read; no count is shown.', "empty(\$offer['unavailable'])"), 'Case facts must state that offer evidence is unavailable instead of inventing a zero.');
$contains($readService, array(
    'public function pendingTeacherResponses(',
    "'teacher_offer'",
    "'offered_teacher_count'",
    "'response_remaining_seconds'",
    "'response_remaining_label'",
    "'response_deadline_iso'",
    'remainingLabel(',
), 'Intro rows must carry the remaining acceptance time and the number of Teachers already offered.');
$contains($readService, array(
    "'teacher_response' => (string) (\$case['teacher_response'] ?? '')",
    "'teacher_offer' => (array) (\$case['teacher_offer'] ?? array())",
), 'The intro queue row projection must copy the composed Teacher response and offer evidence.');
$contains($view, array(
    "'Teacher response', \$case['teacher_response']",
    'Teachers offered',
    'data-dzn-offer-deadline',
    'data-dzn-offer-countdown',
), 'A case must still show the Teacher response window and offer count in its facts.');
$contains($adminJs, array('data-dzn-offer-deadline', 'offerRemainingLabel', 'updateOfferCountdowns', "classList.toggle('is-expired'"), 'The admin queue must refresh the remaining acceptance time from the authoritative UTC deadline.');
$contains($css, array('.dzn-offer-window', '.dzn-offer-window.is-expired'), 'The response window and expired state need an explicit visual treatment.');
$contains($css, array('.dzn-enrolment__hero', '.dzn-booking-table', '.dzn-class-table', '.dzn-case-grid', '.dzn-timeline', '@media (max-width: 782px)'), 'The workspace needs responsive desktop/tablet/mobile styling.');
$expect(!str_contains($readService, 'SELECT * FROM {$this->p}booking_request_contact_snapshots'), 'The read projection must not leak full contact snapshots into unrelated rows.');

$agreement = $read('src/Core/Application/AdministratorAgreementService.php');
$finalAcceptance = $read('src/Core/Application/FinalAcceptanceService.php');
$preparationService = $read('src/Core/Application/PostIntroPreparationService.php');
$continuationService = $read('src/Core/Application/PostIntroContinuationService.php');
$overridePolicy = $read('src/Core/Application/IntroRecurringSlotOverridePolicy.php');
$lifecycleService = $read('src/Core/Application/IntroLessonLifecycleService.php');
$contains($agreement, array(
    'public function execute(',
    'OUTCOME_INTRO',
    'OUTCOME_FULL_TERM',
    'administratorTotalOverrideConfirmDelivery',
    'recordAdministrativeCompletion',
    'continueAsAdministrator',
    'administrator_agreement_executed',
    'original_requested_time',
    'BookingTeacherOccupancyReadService',
    'studentOccupancyConflicts',
    "include_open_requests",
    'attestation',
    'administratorId',
), 'The administrator agreement executor must sequence the existing authorities, preserve the original time and refuse real collisions.');
$contains($agreement, array('Full term', 'Intro'), 'The administrator execution path must offer Intro and Full term only.');
$expect(!str_contains($agreement, 'single_class'), 'The single-class option must not be introduced.');
$contains($controller, array("case 'execute_agreement':", 'AdministratorAgreementService', 'agreement_outcome', 'attestation'), 'The Execute agreement command must be dispatched through the workspace controller.');
$contains($view, array('executeAgreement(', 'id="dzn-execute-agreement"', "'execute_agreement'", 'agreement_outcome', 'value="intro"', 'value="full_term"', 'attestation', 'Agreement note'), 'The case page must expose the single Execute agreement card with Intro, Full term and one agreement note.');
$expect(strpos($view, 'self::executeAgreement($case);') < strpos($view, 'self::caseActions($case);'), 'The Execute agreement card must render before the advanced action stack.');
$contains($finalAcceptance, array('public function acceptAttested(', "'administrator_attested'", 'attestationNoteDigest', 'Attesting administrator does not exist'), 'The administrator-attested acceptance must record the administrator route while preserving the strict Student/guardian route.');
$contains($preparationService, array('public function recordAdministrativeCompletion(', "'administrator_completion'", 'Administrative completion:', 'intro_booking_not_confirmed', 'intro_outcome_already_recorded'), 'Administrative completion must be a distinct, audited source that triggers the normal preparation.');
$contains($continuationService, array('public function continueAsAdministrator(', 'acceptAttested', 'offline_paid', 'payment_received', 'student_acceptance_capacity_unresolved', 'ManualPaymentSettlementService'), 'The administrator continuation must record acceptance, create the normal offer/payment and leave classes gated on verified payment.');
$contains($overridePolicy, array('ADMIN_BASIS', 'administrator_attested_outside_availability', "in_array(\$actorType, array('teacher', 'administrator')"), 'An administrator-rescheduled slot outside published availability must be recorded as an auditable recurring-slot override.');
$contains($lifecycleService, array('bool $administratorOverride = false', 'IntroRecurringSlotOverridePolicy::ADMIN_BASIS', '$administratorOverride && $actorType === \'administrator\''), 'The reschedule authority must allow the administrator override without changing the Teacher route.');
$contains($lifecycleService, array('public function closeAsStudentNoShow(', "NO_SHOW_REASON = 'student_no_show'", "'booking_request.intro_student_no_show'", 'reclassifyClosure', 'reclassifyCoordinationCase'), 'The workspace must close a Student no-show through the same authority and reclassify an existing closure in place.');
$contains($read('src/Admin/View/CoordinationWorkspaceView.php'), array('studentNoShowForm(', "'intro_no_show'", 'Close as Student no-show'), 'The coordination dashboard must expose the close-as-no-show control.');
$contains($preparationService, array('public function correctOutcome(', 'assertCorrectionScope', 'withdrawIntroLesson', 'booking_request.intro_outcome_corrected'), 'A recorded intro outcome must be correctable inside an audited, pre-continuation boundary.');
$retirement = $read('src/Core/Application/HistoricalEnrolmentRetirementService.php');
$assessment = $read('src/Core/Application/EnrolmentConversionAssessment.php');
$contains($assessment, array('if ($row->archived_at !== null) continue;'), 'A retired historical enrolment must stop blocking the canonical conversion.');
$contains($retirement, array(
    'function retire(',
    "record_model !== 'legacy_phase1'",
    'historical_enrolment_has_lineage',
    'historical_enrolment_has_lessons',
    "'enrolment.historical_retired'",
    "'archived_at'",
), 'Retiring a historical enrolment must be an audited archive of a legacy row, never a delete.');
$notContains($retirement, array('DELETE FROM', 'wp_delete_post'), 'Retiring a historical enrolment must never delete a row.');
$contains($controller, array("case 'retire_historical_enrolment':", 'HistoricalEnrolmentRetirementService', "'dzn_manage_lessons'"), 'The workspace must dispatch the historical retirement command behind the lessons capability.');
$contains($view, array('historicalRetirementForm(', 'name="enrolment_id"', 'retire_historical_enrolment', 'Retire historical enrolment'), 'The workspace must offer the historical retirement control in the enrolment dialog.');
$workspaceRead = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$contains($workspaceRead, array('public function historicalEnrolmentOptions(', "e.record_model='legacy_phase1' AND e.archived_at IS NULL"), 'The retirement list must read historical rows directly, not through the class-allocation filters.');
$contains($view, array('$read->historicalEnrolmentOptions()'), 'The retirement control must list the historical enrolments the allocation list hides.');

$contains($repositoryForAdmin, array(
    'public function purchaseForOffer(int $offerId, bool $lock = false): ?object {',
    'return $wpdb->get_row($wpdb->prepare(',
    '"SELECT * FROM {$this->p}commercial_purchases WHERE offer_id=%d ORDER BY id DESC LIMIT 1" . ($lock ? \' FOR UPDATE\' : \'\'),',
    'public function purchaseForOfferChecked(',
), 'The shared purchaseForOffer read must keep its original body/caller scope; notification uses the checked lookup.');
$contains($postIntro, array('purchaseForOfferChecked((int) $prep->offer_id, $lock)'), 'Post-intro notification administration must use the checked paid-offer lookup.');

echo "Enrolment administration workspace contract passed\n";
