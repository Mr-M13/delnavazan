<?php
/**
 * Source and unit contract for the Academy tab.
 *
 * The tab is its own primary area and a new, isolated ledger. This contract proves it
 * is registered in the shared shell after Overview, partitions every introduction into
 * exactly one section, presents the requested columns — the Student contact on record,
 * the intake date and the scheduled time, without the retired Stage column — and exposes
 * the four total-override introduction commands, including Create on the section top row.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$require = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
if (!function_exists('get_option')) {
    function get_option($key, $default = false) {
        return array_key_exists($key, $GLOBALS['dzn_tab_test_options'] ?? array())
            ? $GLOBALS['dzn_tab_test_options'][$key] : $default;
    }
}

$shell = $read('src/Admin/Controller/AdminShellController.php');
$menu = $read('src/Admin/Controller/Menu.php');
$bootstrap = $read('delnavazan-platform.php');
$controller = $read('src/Admin/Controller/AcademyTabController.php');
$commands = $read('src/Core/Application/AcademyIntroCommandService.php');
$offers = $read('src/Core/Application/CommercialOfferService.php');
$rule = $read('src/Core/Application/CanonicalContinuationRule.php');
$continuationService = $read('src/Core/Application/CanonicalContinuationService.php');
$reservationRepository = $read('src/Core/Infrastructure/Repository/CanonicalContinuationRepository.php');
$service = $read('src/Core/Application/AcademyTabReadService.php');
$view = $read('src/Admin/View/AcademyTabView.php');
$css = $read('src/Admin/Assets/admin.css');
$js = $read('src/Admin/Assets/academy-tab.js');

// Enrolments is a primary area in its own right, immediately after Overview.
$require(str_contains($shell, "'enrolments' => ['Enrolments'"), 'Enrolments must be its own primary area');
$require(str_contains($shell, "['Enrolments', 'dzn-academy', Menu::ENROLMENT_WORKSPACE_CAP]"), 'Enrolments must be the primary area destination');
$require(str_contains($shell, "'dzn-academy' => 'enrolments'"), 'dzn-academy must resolve to the Enrolments area');
$require(8 === preg_match_all("/\\n        '([a-z]+)' => \\['(?:Overview|Enrolments|Students|Teachers|Notifications|Finance|CRM|Settings)'/", $shell), 'Exactly eight primary areas must exist');
$require(strpos($shell, "'enrolments' => ['Enrolments'") > strpos($shell, "'overview' => ['Overview'"), 'Enrolments must follow Overview');
$require(strpos($shell, "'students' => ['Students'") > strpos($shell, "'enrolments' => ['Enrolments'"), 'Enrolments must precede Students');
$require(str_contains($shell, "wp_enqueue_script('dzn-academy-tab'"), 'The Enrolments interaction script must load only on this page');
$require(str_contains($menu, "['Enrolments', self::ENROLMENT_WORKSPACE_CAP, 'dzn-academy'"), 'Enrolments must be a registered, capability-checked page');
$require(str_contains($bootstrap, 'AcademyTabController::register()'), 'The plugin bootstrap must register the Academy controller');
$require(str_contains($controller, "public const PAGE = 'dzn-academy'"), 'The canonical page slug must be dzn-academy');
$require(str_contains($controller, 'check_admin_referer'), 'Commands must verify a nonce');
$require(str_contains($controller, 'wp_safe_redirect'), 'Commands must redirect through a safe, server-built destination');
$require(!str_contains($controller, 'dzn-enrolment-workspace') && !str_contains($controller, 'dzn-enrolment&'), 'The Academy tab must never hand off to another screen');
$require(!str_contains($controller, "'open'"), 'The retired Open-record handoff must be gone');

// Four introduction commands, all total override, all through the new command surface.
foreach (array('create_intro', 'cancel_intro', 'reschedule_intro', 'allocate_intro') as $operation) {
    $require(str_contains($controller, $operation), 'Missing Academy command: ' . $operation);
}
// Rebooking replaces one introduction with a new one without inventing any authority.
$require(str_contains($controller, "'rebook_intro'"), 'Rebook must be a first-class Academy command');
$require(str_contains($commands, 'function rebook('), 'Rebook must own its command');
$require(str_contains($commands, 'academy-rebook-cancel:'), 'Rebook must cancel the live confirmation through the lifecycle authority under its own key');
$require(str_contains($commands, 'intro_rebook_payment_exists'), 'Rebook must refuse an introduction whose plan already holds money');
$require(str_contains($commands, 'superseded_by_rebook'), 'Rebook must record why the previous introduction and plan were replaced');
$require(str_contains($commands, 'booking_request.intro_rebooked'), 'Rebook must write its own audit evidence');
$require(str_contains($commands, 'academy-rebook.'), 'The rebook intake key must use the intake alphabet (dots), never colons');
$require(str_contains($view, 'data-dzn-academy-open="rebook"') && str_contains($view, 'id="dzn-academy-rebook"'), 'The Academy row must offer the rebook dialog');
$require(!str_contains($commands, 'DELETE FROM') && !str_contains($commands, 'wp_delete_post'), 'Rebook must archive by state, never delete the previous introduction');
$require(str_contains($view, 'self::completedActions($row, $completion, $canRebook, $baseUrl)'), 'A completed introduction must offer the same rebook command as a booked one');
$require(str_contains($controller, "\$operation !== 'rebook_intro'"), 'Rebook must not require the live confirmation version that cancel and reschedule need');

// Three continuation commands on a completed introduction, each through its existing authority.
foreach (array('start_enrolment', 'resend_payment_link', 'decline_continuation') as $operation) {
    $require(str_contains($controller, $operation), 'Missing completed-introduction command: ' . $operation);
}
$require(str_contains($commands, 'PostIntroContinuationService') && str_contains($commands, 'continueAsAdministrator'), 'Start enrolment must reuse the administrator continuation authority');
$require(str_contains($commands, 'PostIntroNotificationAdministrationService') && str_contains($commands, 'resendPaymentLink('), 'Resend must reuse the payment-link notification authority');
$require(str_contains($commands, 'CanonicalContinuationService') && str_contains($commands, 'stopContinuationAsAdministrator'), 'Not converted must be the canonical continuation decision, not a private flag');
$require(str_contains($commands, "post_intro.declined"), 'A staff decline must write its own audit evidence');
$require(str_contains($commands, "'payment_mode' => 'pending'"), 'Starting an enrolment must never claim a payment');
$require(str_contains($commands, 'AdministratorIntroBookingService'), 'Create must reuse the administrator introduction booking authority');
$require(str_contains($commands, 'academy-create:'), 'Create must key its own idempotent creation command');
$require(str_contains($commands, 'administratorTotalOverrideReschedule'), 'Reschedule must use the total-override lifecycle path');
$require(str_contains($commands, "booking_request.intro_teacher_allocated"), 'Teacher allocation must write its own audit evidence');
$require(str_contains($commands, 'activeTeachers()'), 'Allocation must list active Teachers');
// Allocation of an existing confirmation is reallocation; an unconfirmed request uses the
// manual-match authority. The two commands must stay distinct.
$require(str_contains($commands, 'function manualMatch(') && str_contains($commands, 'AdministratorBookingMatchService'), 'An unconfirmed request must use the manual-match authority');
$allocateStart = strpos($commands, 'public function allocate(');
$allocateEnd = strpos($commands, 'Coordinate one unconfirmed request by matching it to a Teacher');
$require($allocateStart !== false && $allocateEnd !== false && $allocateEnd > $allocateStart, 'Allocation must have a bounded body');
$require(!str_contains(substr($commands, $allocateStart, $allocateEnd - $allocateStart), 'AdministratorBookingMatchService'), 'Allocation must not reuse the manual-match authority');
$require(str_contains($commands, "teacher_email_digest"), 'Teacher allocation must queue background Meet co-host repair');
$require(str_contains($commands, "'rescheduled'"), 'Allocation must queue the normal reschedule notification');

// Read-only boundary for the ledger service.
$require(!preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i', $service), 'The Academy read service must not write');
$require(!str_contains($service, '->query('), 'The Academy read service must not issue raw write queries');
$require(str_contains($service, '$wpdb->prepare('), 'Identifiers and limits must be prepared');
$require(str_contains($service, 'privacy_erased_at IS NULL'), 'Privacy-erased introductions must never render');
$require(str_contains($service, 'canonical_continuation_cases'), 'Converted introductions must be detected from the continuation case');
$require(str_contains($service, "e.lifecycle_state IN ('current','paused')"), 'Academy Enrolments must list paid, running enrolments only');
$require(!str_contains($service, "e.lifecycle_state IN ('authorised'"), 'A pre-payment authorised enrolment must never appear in Academy Enrolments');
$require(str_contains($service, 'preparation_enrolment_lifecycle') && str_contains($service, 'continuation_enrolment_lifecycle'), 'Converted detection must read the linked enrolment lifecycle');

// Pre-booking work stays in the ledger. A submitted request without a confirmation is
// still New introductions work while it waits for an accepted Service Arrangement
// (light red: it needs a Teacher) or for the offered Teacher to answer (light yellow).
$require(str_contains($service, 'function awaitingRows('), 'The Academy ledger must read pre-booking requests');
$require(str_contains($service, 'booking_allocation_offers') && str_contains($service, 'accepted_service_arrangements'), 'Pre-booking rows must come from the live offer and accepted-arrangement truth');
$require(str_contains($service, "po.state='pending'") && str_contains($service, 'po.active_slot=1'), 'Only a live Teacher offer may count as waiting for the Teacher');
$require(str_contains($service, "cc.id IS NOT NULL AND r.student_id IS NOT NULL AND asa.id IS NULL"), 'A missing acceptance must require the resolved identity and the absent arrangement');
$require(str_contains($service, 'booking_request_confirmations ac') && str_contains($service, 'NOT EXISTS'), 'A booked introduction must never duplicate as a pre-booking row');
$require(str_contains($service, "'awaiting_state'") && str_contains($service, "'awaiting_teacher'") && str_contains($service, "'needs_teacher'"), 'The row must distinguish waiting for the Teacher from needing one');
$require(str_contains($view, "'dzn-academy-row--needs-teacher'") && str_contains($view, "'dzn-academy-row--awaiting-teacher'"), 'Both pre-booking waits must highlight their rows');
$require(str_contains($view, 'dzn-academy-badge--needs_teacher') && str_contains($view, 'Needs Teacher'), 'A row that needs a Teacher must say so');
$require(str_contains($view, 'dzn-academy-badge--awaiting_teacher') && str_contains($view, 'Awaiting Teacher acceptance'), 'A row waiting for the Teacher must say so');
$require(str_contains($css, '.dzn-academy-row--needs-teacher') && str_contains($css, '.dzn-academy-row--awaiting-teacher'), 'The two pre-booking waits need their own row styles');
$require(str_contains($css, '#fdf1f1') && str_contains($css, '#fdf8e8'), 'The waits must use a light red and a light yellow row background');
require_once $root . '/src/Core/Application/EmergencySuspensionPolicy.php';
require_once $root . '/src/Core/Application/EmergencySuspensionService.php';
require_once $root . '/src/Core/Application/CanonicalContinuationValidator.php';
require_once $root . '/src/Core/Application/CanonicalContinuationRule.php';
require_once $root . '/src/Core/Application/AcademyTabReadService.php';
$require(\Delnavazan\Platform\Core\Application\AcademyTabReadService::awaitingState((object) array('awaiting_offer_id' => 5, 'awaiting_teacher_id' => 9)) === 'awaiting_teacher', 'A live offer must read as waiting for the Teacher');
$require(\Delnavazan\Platform\Core\Application\AcademyTabReadService::awaitingState((object) array('awaiting_offer_id' => 0, 'awaiting_teacher_id' => 0)) === 'needs_teacher', 'No live offer must read as needing a Teacher');
$require(\Delnavazan\Platform\Core\Application\AcademyTabReadService::awaitingStage('awaiting_teacher')['key'] === 'awaiting_teacher', 'The waiting state must carry its own stage');
$require(\Delnavazan\Platform\Core\Application\AcademyTabReadService::awaitingStage('needs_teacher')['label'] === 'Needs Teacher', 'The missing-Teacher stage must say Needs Teacher');
$require(\Delnavazan\Platform\Core\Application\AcademyTabReadService::classify(array('converted' => true), '2026-12-08 12:00:00') === 'converted', 'A converted introduction must leave the introduction ledger');
$convertedEnrolment = new ReflectionMethod(\Delnavazan\Platform\Core\Application\AcademyTabReadService::class, 'convertedEnrolment');
$convertedEnrolment->setAccessible(true);
$authorisedEnrolment = (object) array('preparation_enrolment_id' => 7, 'preparation_enrolment_model' => 'canonical_student_course_v1', 'preparation_enrolment_lifecycle' => 'authorised', 'preparation_enrolment_status' => 'canonical');
$require($convertedEnrolment->invoke(null, $authorisedEnrolment, 'preparation') === false, 'An authorised pre-payment enrolment is not a conversion');
$activeEnrolment = clone $authorisedEnrolment;
$activeEnrolment->preparation_enrolment_lifecycle = 'current';
$require($convertedEnrolment->invoke(null, $activeEnrolment, 'preparation') === true, 'A current, paid enrolment is a conversion');

// Presentation: requested columns, in-page commands and the collapsed history.
foreach (array(
    array('intro', 'student', 'Student'),
    array('intro', 'intake', 'Intake date'),
    array('intro', 'instrument', 'Instrument'),
    array('intro', 'course', 'Course'),
    array('intro', 'teacher', 'Teacher'),
    array('intro', 'booked', 'Booked time'),
    array('intro', 'lapsed', 'Lapsed'),
    array('intro', 'term', 'Term'),
    array('intro', 'expiry', 'Expiry'),
    array('coordination', 'student', 'Student'),
    array('coordination', 'requested', 'Requested times'),
    array('coordination', 'intake', 'Intake date'),
    array('coordination', 'teacher', 'Teacher'),
    array('coordination', 'urgency', 'Priority'),
    array('enrolment', 'student', 'Student'),
    array('enrolment', 'instrument', 'Instrument'),
    array('enrolment', 'teacher', 'Teacher'),
    array('enrolment', 'next_class', 'Next class'),
    array('enrolment', 'term', 'Term'),
    array('enrolment', 'term_number', 'Term no.'),
    array('enrolment', 'class', 'Class'),
    array('enrolment', 'replacement', 'Replacement'),
) as [$table, $key, $label]) {
    $require(str_contains($view, "self::sortHead('{$table}', '{$key}', '{$label}'"), 'Missing Academy sortable column: ' . $label);
}
$require(str_contains($view, 'aria-sort='), 'Academy headers must expose their sort state');
$require(!str_contains($view, '<th scope="col">Stage</th>'), 'The retired Stage column must not render');
$require(str_contains($view, 'data-dzn-academy-open="create"'), 'The booked section must offer the Create intro command on its top row');
$require(str_contains($view, "<dialog id=\"dzn-academy-create\""), 'Create intro must open an in-page dialog');
$require(str_contains($view, 'name="student_id"') && str_contains($view, 'name="course_id"') && str_contains($view, 'name="staff_reason"'), 'Create must collect the Student, the introductory Course and the staff reason');
$require(str_contains($service, "'student_email'") && str_contains($service, "'student_mobile'") && str_contains($service, "'student_country'"), 'Each row must carry the Student contact on record');
$require(str_contains($service, 'contact_email') && str_contains($service, 'contact_mobile'), 'The intake snapshot must back the Student contact when the record is empty');
$require(str_contains($view, 'request_created_at'), 'The intake date must come from the booking request creation instant');
$require(str_contains($view, 'wp_nonce_field(AcademyTabController::ACTION'), 'Every command form must carry the controller nonce');
$require(str_contains($view, 'AcademyClock::identifier()'), 'The Academy clock must be the single Academy timezone resolver');
$require(!str_contains($view, 'EnrolmentDeskView') && !str_contains($view, 'AcademyDashboardScreen'), 'The Enrolments tab must not reuse an older screen design');
$require(!is_file($root . '/src/Admin/Controller/EnrolmentDeskController.php') && !is_file($root . '/src/Admin/View/EnrolmentDeskView.php') && !is_file($root . '/src/Admin/View/EnrolmentOverviewView.php'), 'The retired Enrolment desk files must be deleted');
$require(str_contains($view, '<details class="dzn-academy-section dzn-academy-past">'), 'Past introductions must be collapsed');
// Only the Past introduction section collapses. A class-evidence <details> inside the
// enrolment expansion is a different, per-class disclosure and must not be mistaken for a
// second collapsed introduction section.
$require(substr_count($view, '<details class="dzn-academy-section') === 1, 'Past introductions must be the only collapsed introduction section');
$require(str_contains($view, "array('Teacher'") && str_contains($view, "array('Student'") && str_contains($view, "array('Academy'"), 'Every time must render Teacher, Student and Academy clocks');
$require(str_contains($view, '<dialog id="dzn-academy-reschedule"') && str_contains($view, '<dialog id="dzn-academy-allocate"'), 'Reschedule and Allocate must open in-page dialogs');
$require(!str_contains($view, 'window.open'), 'Commands must not open a new window');
$require(substr_count($view, 'target="_blank"') === 2 && substr_count($view, 'target="_blank" rel="noopener noreferrer"') === 2, 'Only the WhatsApp dialog and direct Student WhatsApp link may leave the page, and both must be isolated from the opener');
$require(str_contains($view, 'dzn-academy-recording-icon--recorded') && str_contains($view, 'aria-label="Recording choice recorded"') && !str_contains($view, '>Recording choice recorded<'), 'A recorded recording choice must render as a compact camera icon without repeating the text label');
$require(str_contains($view, 'studentWhatsApp') && str_contains($view, 'https://wa.me/') && str_contains($view, 'dzn-academy-whatsapp'), 'The Student field must offer a direct WhatsApp link');
$require(str_contains($service, 'student_whatsapp') && str_contains($service, 'contact_whatsapp'), 'Student rows must carry the recorded WhatsApp number with the intake snapshot fallback');
$require(str_contains($css, '.dzn-academy-recording-icon--recorded') && str_contains($css, '.dzn-academy-whatsapp'), 'The camera icon and WhatsApp button need compact Academy styles');
$require(str_contains($view, 'name="local_date"') && str_contains($view, 'name="local_time"') && str_contains($view, 'name="timezone"'), 'Reschedule must collect a new date, time and timezone');
$require(str_contains($view, '<dialog id="dzn-academy-enrol"') && str_contains($view, '<dialog id="dzn-academy-decline"') && str_contains($view, '<dialog id="dzn-academy-whatsapp"'), 'The completed-introduction commands must open in-page dialogs');
$require(str_contains($view, 'name="plan_kind"') && str_contains($view, 'name="note"'), 'Starting an enrolment and closing the continuation must collect their attestation');
$require(str_contains($view, '{{name}}') && str_contains($view, '{{teacher}}') && str_contains($view, '{{course}}') && str_contains($view, '{{portal_url}}'), 'The WhatsApp message must keep its reviewed placeholders');
$require(str_contains($js, 'wa.me/') && str_contains($js, 'encodeURIComponent'), 'The message must open in WhatsApp with the text prefilled');
$require(str_contains($service, 'continuation_decision') && str_contains($service, 'preparation_uid'), 'The row must carry the continuation state the commands act on');

// The new introductions, the expandable enrolment classes and the trailing history.
$require(str_contains($view, 'New introductions'), 'The waiting section must be called New introductions');
$require(str_contains($view, 'Coordination <span'), 'Unconfirmed requests must have their own Coordination table');
$require(str_contains($view, 'Completed introductions <span'), 'Completed introductions must have their own table');
$require(!str_contains($view, 'Booked introductions'), 'The retired Booked introductions title must be gone');
$require(str_contains($view, 'Not converted introductions') && !str_contains($view, 'Past introductions'), 'The history section must be called Not converted introductions');
$require(strpos($view, 'self::enrolmentSection(') < strpos($view, 'self::pastSection('), 'Not converted introductions must be rendered after the Enrolments section');
$require(strpos($view, 'self::pastSection(') < strpos($view, 'self::waitingSection('), 'The waiting list must be rendered as the last ledger table after Not converted introductions');
foreach (array(
    "dzn-academy:ui-state",
    'sessionStorage',
    'saveInterfaceState',
    'restoreInterfaceState',
    'scrollTo',
    'details',
    'aria-expanded',
) as $jsNeedle) {
    $require(str_contains($js, $jsNeedle), 'Applying an Enrolments change must restore the scroll position and the open disclosures: ' . $jsNeedle);
}
$require(str_contains($view, 'data-dzn-academy-toggle=') && str_contains($view, 'dzn-academy-classes-row'), 'An enrolment must expand to its classes');
$require(str_contains($view, 'dzn-academy-class-table') && str_contains($view, 'dzn-academy-intake__date') && str_contains($view, 'dzn-academy-intake__time'), 'The classes must list their status and the intake time must sit under the date');
foreach (array('class_absent', 'class_cancel_lesson', 'class_reschedule') as $operation) {
    $require(str_contains($controller, $operation), 'Missing Academy class command: ' . $operation);
}
$require(str_contains($controller, 'AcademyClassCommandService'), 'Class commands must reuse the Academy class command surface');
$require(str_contains($css, '.dzn-academy-class-table') && str_contains($css, '.dzn-academy-intake'), 'The class list and the two-line intake need their own styles');
$require(str_contains($service, "'can_absent'") && str_contains($service, "'can_cancel'") && str_contains($service, "'can_reschedule'"), 'Each class must carry the actions its state allows');

// Cancellation releases the applicable schedule version and cancels the Lesson as one durable
// fact: a failure in either half rolls back both, and a missing version can never be skipped.
$classCommands = $read('src/Core/Application/AcademyClassCommandService.php');
$scheduleAuthority = $read('src/Core/Application/CanonicalLessonScheduleService.php');
$lessonAuthority = $read('src/Core/Application/CanonicalLessonAuthorityService.php');
$require(!str_contains($classCommands, 'if ($scheduleVersionId > 0)'), 'Cancellation must never silently skip the schedule release');
$require(str_contains($classCommands, 'if ($scheduleVersionId < 1) throw new \InvalidArgumentException(') && str_contains($classCommands, "'stale_schedule_version'"), 'An Academy cancellation must require the applicable schedule version');
$require(str_contains($classCommands, 'releaseWithinTransaction(') && str_contains($classCommands, 'cancelWithinTransaction('), 'Cancellation must use the caller-owned transaction variants of both authorities');
$require(strpos($classCommands, 'releaseWithinTransaction(') < strpos($classCommands, 'cancelWithinTransaction('), 'The occurrence must be released before the Lesson is cancelled');
$require(1 === substr_count($classCommands, '->begin()') && 1 === substr_count($classCommands, '->commit()') && str_contains($classCommands, '->rollback()'), 'Release and cancellation must commit or roll back together');
$require(str_contains($classCommands, 'current_user_can(self::CANCEL_CAP) && current_user_can(self::RESCHEDULE_CAP)'), 'Cancel visibility must require both the Lesson and schedule authorities');
$require(str_contains($classCommands, "'academy-class-cancel:' . \$lessonId . ':' . \$scheduleVersionId . ':' . \$reason . ':' . hash('sha256', \$reference) . ':' . (int) get_current_user_id()"), 'Cancellation idempotency must cover the full request: version, reason, evidence reference and actor');
$require(str_contains($classCommands, 'storedCancellationEvidenceAt') && str_contains($classCommands, "->evidence_at"), 'An identical retry must reuse durable evidence rather than regenerate conflicting evidence');
$require(str_contains($scheduleAuthority, 'function releaseWithinTransaction(') && str_contains($lessonAuthority, 'function cancelWithinTransaction('), 'Both authorities must expose a caller-owned transaction variant');
$require(str_contains($lessonAuthority, 'bool $ownTransaction=true') && str_contains($lessonAuthority, '},$ownTransaction);'), 'The Lesson transition must honour the caller-owned transaction');

$futureClass = \Delnavazan\Platform\Core\Application\AcademyTabReadService::classActions(true, false, 7);
$require($futureClass['cancel'] && $futureClass['reschedule'] && !$futureClass['absent'], 'A future authorised class with a schedule version must offer Cancel and Change time');
$endedClass = \Delnavazan\Platform\Core\Application\AcademyTabReadService::classActions(true, true, 7);
$require($endedClass['absent'] && $endedClass['cancel'] && !$endedClass['reschedule'], 'An ended authorised class must offer Absent and Cancel, never Change time');
$unscheduledClass = \Delnavazan\Platform\Core\Application\AcademyTabReadService::classActions(true, false, 0);
$require(!$unscheduledClass['cancel'] && !$unscheduledClass['reschedule'] && !$unscheduledClass['absent'], 'An authorised class without an applicable schedule version must offer no schedule action');
$require(!\Delnavazan\Platform\Core\Application\AcademyTabReadService::classActions(false, false, 7)['cancel'], 'A non-authorised class must never offer Cancel');
$require(str_contains($service, 'canonical_lesson_schedule_versions') && str_contains($service, 'canonical_lesson_delivery_outcomes'), 'The class list must read the canonical schedule and delivery truth');
$require(str_contains($view, 'name="teacher_id"'), 'Allocate must collect a Teacher');
$require(str_contains($js, 'showModal()'), 'The Academy script must open the in-page dialog');
$require(str_contains($js, 'data-start-utc'), 'The reschedule dialog must prefill from the booked instant');
$require(str_contains($css, '.dzn-academy-table') && str_contains($css, '.dzn-academy-past') && str_contains($css, '.dzn-academy-dialog'), 'Academy styles must be scoped to the new page');

$classify = static fn(array $row): string => \Delnavazan\Platform\Core\Application\AcademyTabReadService::classify($row, '2026-12-08 12:00:00');
$base = array('converted' => false, 'intro_outcome' => '', 'preparation_state' => '', 'confirmation_state' => 'confirmed', 'starts_at_utc' => '2026-12-09 10:00:00', 'ends_at_utc' => '2026-12-09 11:00:00', 'continuation_decision' => '', 'teacher_id' => 3);
$cases = array(
    'converted' => array(array('converted' => true), 'converted'),
    'delivered waiting payment inside window' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared', 'ends_at_utc' => '2026-11-15 11:00:00'), 'completed'),
    'delivered waiting payment after window' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared', 'ends_at_utc' => '2026-10-01 11:00:00'), 'past'),
    'delivered waiting payment inside frozen window' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared', 'ends_at_utc' => '2026-10-01 11:00:00', 'continuation_expires_at' => '2026-12-09 11:00:00'), 'completed'),
    'delivered waiting payment after frozen window' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared', 'ends_at_utc' => '2026-11-15 11:00:00', 'continuation_expires_at' => '2026-10-01 11:00:00'), 'past'),
    'delivered checkout pending after window' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'checkout_pending', 'ends_at_utc' => '2026-10-01 11:00:00'), 'past'),
    'delivered payment received after window' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'payment_received', 'ends_at_utc' => '2026-10-01 11:00:00'), 'completed'),
    'delivered with open continuation' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared', 'continuation_decision' => 'continue'), 'completed'),
    'delivered with recorded decline' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared', 'continuation_decision' => 'not_continuing'), 'past'),
    'delivered without continuation' => array(array('intro_outcome' => 'delivered'), 'past'),
    'delivered expired continuation' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'expired'), 'past'),
    'student no show' => array(array('intro_outcome' => 'student_no_show'), 'past'),
    'teacher cancelled' => array(array('intro_outcome' => 'teacher_cancelled'), 'past'),
    'future confirmed' => array(array(), 'booked'),
    'future intro payment pending' => array(array('confirmation_state' => 'awaiting_payment'), 'booked'),
    'past confirmed awaiting outcome' => array(array('ends_at_utc' => '2026-12-08 10:00:00'), 'past'),
    'past confirmed without a Teacher still waits' => array(array('ends_at_utc' => '2026-12-08 10:00:00', 'teacher_id' => 0), 'booked'),
    'cancelled confirmation' => array(array('confirmation_state' => 'cancelled'), 'past'),
);
foreach ($cases as $label => [$override, $expected]) {
    $actual = $classify(array_merge($base, $override));
    $require($actual === $expected, 'Bucket for ' . $label . ' must be ' . $expected . ', got ' . $actual);
}

$expiredStage = \Delnavazan\Platform\Core\Application\AcademyTabReadService::stage(
    array_merge($base, array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared', 'ends_at_utc' => '2026-10-01 11:00:00')),
    '2026-12-08 12:00:00'
);
$require($expiredStage['key'] === 'not_converted', 'An unpaid introduction past its five-week window must be labelled not converted');

// A lapsed, never-paid continuation can be reopened by an operator. The case keeps its one
// reservation and its authorised interval; a fresh bounded window replaces the lapsed hold under
// its own rule, the stale plan is retired with its Checkout attempts, and the Student chooses the
// plan again. The Teacher's next weekly occurrence is checked before anything moves.
$require(str_contains($controller, 'reopen_continuation'), 'Reopen must be a first-class Academy command');
$require(str_contains($commands, 'function reopenContinuation('), 'Reopen must own its command');
$require(str_contains($commands, 'canReopenContinuation') && str_contains($commands, 'auditReopen'), 'Reopen must expose its authority and write append-only evidence');
$require(str_contains($commands, 'preparationByBooking') && str_contains($commands, 'offerByContinuationCase'), 'Reopen must re-read the preparation and the lapsed offer server-side');
$require(str_contains($commands, 'continuation_reopen_not_lapsed') && str_contains($commands, 'continuation_reopen_payment_exists'), 'Reopen must refuse a live window and a plan that already took money');
$require(str_contains($commands, 'reopenReservation(') && str_contains($commands, 'next_occurrence_utc'), 'Reopen must move the canonical hold and name the checked next occurrence');
$require(str_contains($commands, "'state' => 'prepared'") && str_contains($commands, "'offer_id' => 0") && str_contains($commands, "'offer_uid' => ''"), 'Reopen must return the preparation to the plan chooser with no stale offer');
$require(str_contains($commands, 'post_intro.reopened'), 'Reopen must write its own audit evidence');
$require(str_contains($rule, "public const REOPEN_RULE_VERSION='canonical_continuation_reopen_v1'") && str_contains($rule, 'function reopenExpiresAt('), 'The re-open rule must be a named bounded window');
$require(str_contains($continuationService, 'function reopenReservation(') && str_contains($continuationService, 'reopenCapacity($caseId,$now)'), 'The continuation authority must own the in-place re-open after the capacity check');
$require(str_contains($reservationRepository, 'function reopenReservation(') && str_contains($reservationRepository, '$wpdb->update(') && str_contains($reservationRepository, "'reservation_version'=>\$expectedVersion+1"), 'The single reservation must be updated in place through wpdb::update under a version guard (never raw SQL)');
$require(str_contains($continuationService, "in_array((string)\$reservation->state,array('active','expired'),true)"), 'Reopen must accept an active or lapsed-expired hold but never a released one');
$require(substr_count($reservationRepository, 'insertReservation(') === 1, 'Reopen must never insert a second reservation');
$require(str_contains($offers, 'function closeActiveCheckoutSessions(') && str_contains($offers, 'function closeCheckoutSessions('), 'The commercial authority must close stale hosted Checkout attempts');
$require(str_contains($commands, 'closeActiveCheckoutSessions') && str_contains($commands, '->expire('), 'Reopen must retire the old plan and its sessions through the commercial authority');
$require(str_contains($commands, 'reservation_previous_expires_at') && str_contains($commands, 'reservation_expires_at') && str_contains($commands, 'reservation_rule_version'), 'The audit event must record the reservation old/new expiry and its rule');
$require(str_contains($commands, 'offer_id') && str_contains($commands, 'next_occurrence_utc') && str_contains($commands, 'recorded_by'), 'The audit event must record the old offer, the checked occurrence and the actor');
$require(str_contains($service, "'reopen_eligible'") && str_contains($service, 'commercial_offers ofr'), 'The read model must expose the latest offer and its reopen eligibility');
$require(str_contains($view, 'data-dzn-academy-open="reopen"') && str_contains($view, '<dialog id="dzn-academy-reopen"'), 'The Not converted ledger must offer the reopen dialog');
$require(str_contains($view, 'name="days"'), 'The reopen dialog must bound the payment window');

$reopenBase = array_merge($base, array(
    'intro_outcome' => 'delivered',
    'preparation_state' => 'expired',
    'continuation_decision' => 'continue_with_teacher',
    'offer_id' => 9,
    'offer_state' => 'issued',
    'offer_expires_at' => '2026-10-01 00:00:00',
    'settlement_count' => 0,
    'continuation_expires_at' => '2026-10-01 00:00:00',
));
$require(\Delnavazan\Platform\Core\Application\AcademyTabReadService::reopenEligible($reopenBase, '2026-12-08 12:00:00'), 'A lapsed, never-paid continuation must be reopenable');
$require(!\Delnavazan\Platform\Core\Application\AcademyTabReadService::reopenEligible(array_merge($reopenBase, array('offer_state' => 'accepted')), '2026-12-08 12:00:00'), 'An accepted plan must never be reopened');
$require(!\Delnavazan\Platform\Core\Application\AcademyTabReadService::reopenEligible(array_merge($reopenBase, array('settlement_count' => 1)), '2026-12-08 12:00:00'), 'A plan that took money must never be reopened');
$require(\Delnavazan\Platform\Core\Application\AcademyTabReadService::reopenEligible(array_merge($reopenBase, array('offer_expires_at' => '2026-12-09 00:00:00')), '2026-12-08 12:00:00'), 'A live offer under a closed hold is exactly the repair state and must be reopenable');
$require(!\Delnavazan\Platform\Core\Application\AcademyTabReadService::reopenEligible(array_merge($reopenBase, array('continuation_expires_at' => '2026-12-09 00:00:00')), '2026-12-08 12:00:00'), 'A live continuation window needs no repair');
$require(!\Delnavazan\Platform\Core\Application\AcademyTabReadService::reopenEligible(array_merge($reopenBase, array('preparation_state' => 'payment_received')), '2026-12-08 12:00:00'), 'A paid preparation is never reopened');
$require(!\Delnavazan\Platform\Core\Application\AcademyTabReadService::reopenEligible(array_merge($reopenBase, array('offer_state' => 'expired')), '2026-12-08 12:00:00'), 'A plan already closed as expired must not be revived');

// The validator accepts a live operator re-open hold under its own rule and rejects a released,
// lapsed or unknown one, without weakening the frozen canonical five-week check. This pure fixture
// mirrors one coherent Phase-Q aggregate.
$slot = \Delnavazan\Platform\Core\Application\CanonicalContinuationRule::resolveWallClock('UTC', '2026-05-08', '10:00:00', 45, 15);
$caseRow = (object) array(
    'id' => 7, 'uid' => 'CASE-7', 'intro_lesson_id' => 3, 'intro_schedule_version_id' => 5,
    'student_id' => 31, 'teacher_id' => 41, 'course_id' => 51,
    'rule_version' => \Delnavazan\Platform\Core\Application\CanonicalContinuationRule::RULE_VERSION,
    'case_version' => 1, 'current_decision' => 'continue_with_teacher',
    'created_at' => '2026-05-01 11:00:00', 'created_by' => 1,
    'intro_starts_at_utc' => '2026-05-01 10:00:00', 'intro_ends_at_utc' => '2026-05-01 10:45:00',
    'intro_timezone' => 'UTC', 'intro_local_wall_date' => '2026-05-01', 'intro_local_wall_time' => '10:00:00',
    'decision_at' => '2026-05-01 11:05:00', 'latest_decision_id' => 11,
    'enrolment_id' => null, 'teacher_assignment_id' => null, 'accepted_service_arrangement_id' => null,
);
$decisionRow = (object) array(
    'id' => 11, 'continuation_case_id' => 7, 'decision_sequence' => 1,
    'decision' => 'continue_with_teacher', 'actor_basis' => 'administrator', 'source' => 'administrator',
    'occurred_at' => '2026-05-01 11:05:00', 'recorded_at' => '2026-05-01 11:05:00', 'created_by' => 1,
    'evidence_reference_digest' => str_repeat('a', 64),
);
$lessonRow = (object) array(
    'lesson_type' => 'introductory', 'record_model' => 'legacy_phase1',
    'enrolment_id' => null, 'term_id' => null, 'student_id' => 31, 'teacher_id' => 41,
    'student_status' => 'active', 'teacher_status' => 'active',
    'student_archived_at' => null, 'teacher_archived_at' => null,
    'course_type' => 'introductory', 'course_status' => 'active', 'course_archived_at' => null,
    'course_id' => 51, 'course_instrument_id' => 61, 'current_schedule_version_id' => 5,
);
$occurrenceRow = (object) array(
    'id' => 5, 'lesson_id' => 3, 'superseded_at' => null,
    'starts_at_utc' => '2026-05-01 10:00:00', 'ends_at_utc' => '2026-05-01 10:45:00',
    'schedule_timezone' => 'UTC', 'local_wall_date' => '2026-05-01', 'local_wall_time' => '10:00:00',
);
$courseRow = (object) array('status' => 'active', 'archived_at' => null, 'course_type' => 'introductory', 'instrument_id' => 61);
$slotAuthorityRow = (object) array(
    'id' => 21, 'intro_lesson_id' => 3, 'intro_schedule_version_id' => 5,
    'student_id' => 31, 'teacher_id' => 41, 'course_id' => 51,
    'rule_version' => \Delnavazan\Platform\Core\Application\CanonicalContinuationRule::RULE_VERSION,
    'authority_basis' => 'administrator_attestation', 'reason_code' => 'agreed_regular_slot',
    'evidence_reference_digest' => str_repeat('b', 64),
    'evidence_at' => '2026-05-01 11:00:00', 'recorded_at' => '2026-05-01 11:00:00', 'recorded_by' => 1,
    'schedule_timezone' => 'UTC', 'local_wall_date' => '2026-05-08', 'local_wall_time' => '10:00:00',
    'duration_minutes' => 45, 'buffer_minutes' => 15,
    'starts_at_utc' => $slot['starts_at_utc'], 'ends_at_utc' => $slot['ends_at_utc'], 'occupied_ends_at_utc' => $slot['occupied_ends_at_utc'],
);
$reservationRow = static function (string $ruleVersion, string $state, string $expiresAt) use ($slot): object {
    return (object) array(
        'id' => 71, 'continuation_case_id' => 7, 'decision_id' => 11, 'slot_authority_id' => 21,
        'teacher_id' => 41, 'student_id' => 31, 'course_id' => 51,
        'source_intro_lesson_id' => 3, 'source_intro_schedule_version_id' => 5,
        'starts_at_utc' => $slot['starts_at_utc'], 'ends_at_utc' => $slot['ends_at_utc'], 'occupied_ends_at_utc' => $slot['occupied_ends_at_utc'],
        'duration_minutes' => 45, 'buffer_minutes' => 15, 'schedule_timezone' => 'UTC',
        'local_wall_date' => '2026-05-08', 'local_wall_time' => '10:00:00',
        'reserved_at' => '2026-05-01 11:00:00', 'expires_at' => $expiresAt, 'state' => $state,
        'rule_version' => $ruleVersion, 'reservation_version' => 1, 'created_by' => 1,
    );
};
$validAggregate = static function (object $reservation) use ($caseRow, $decisionRow, $lessonRow, $occurrenceRow, $courseRow, $slotAuthorityRow): bool {
    return \Delnavazan\Platform\Core\Application\CanonicalContinuationValidator::valid(
        $caseRow, array($decisionRow), $reservation, array(), $lessonRow, $occurrenceRow, $courseRow,
        null, null, null, $slotAuthorityRow
    );
};
$future = gmdate('Y-m-d H:i:s', time() + 86400);
$past = gmdate('Y-m-d H:i:s', time() - 60);
$require($validAggregate($reservationRow(\Delnavazan\Platform\Core\Application\CanonicalContinuationRule::RULE_VERSION, 'active', '2026-06-05 10:45:00')), 'A frozen canonical hold must keep validating');
$require($validAggregate($reservationRow(\Delnavazan\Platform\Core\Application\CanonicalContinuationRule::REOPEN_RULE_VERSION, 'active', $future)), 'A live operator re-open hold must validate');
$require(!$validAggregate($reservationRow(\Delnavazan\Platform\Core\Application\CanonicalContinuationRule::REOPEN_RULE_VERSION, 'released', $future)), 'A released re-open hold must never validate');
$require(!$validAggregate($reservationRow(\Delnavazan\Platform\Core\Application\CanonicalContinuationRule::REOPEN_RULE_VERSION, 'active', $past)), 'A lapsed re-open hold must never validate');
$require(!$validAggregate($reservationRow('canonical_continuation_other_v1', 'active', $future)), 'An unknown reservation rule must never validate');
$GLOBALS['dzn_tab_test_options'] = array(\Delnavazan\Platform\Core\Application\EmergencySuspensionPolicy::OPTION => array(
    'version' => 1,
    'suspensions' => array(array(
        'id' => 'BCP-CONTRACT-TEST', 'started_at_utc' => '2020-01-01 00:00:00', 'started_by' => 1,
        'start_note' => 'Emergency suspension contract fixture', 'reopened_at_utc' => null,
        'reopened_by' => null, 'reopen_note' => '', 'grace_days' => 7, 'grace_until_utc' => null,
        'exemptions' => array(),
    )),
));
$require($validAggregate($reservationRow(\Delnavazan\Platform\Core\Application\CanonicalContinuationRule::REOPEN_RULE_VERSION, 'active', $past)), 'A lapsed re-open hold remains capacity-effective during active emergency suspension');
$require(\Delnavazan\Platform\Core\Application\EmergencySuspensionService::reservationExpiryCutoff(gmdate('Y-m-d H:i:s')) === null, 'Reservation SQL cutoff stays open during active suspension');
unset($GLOBALS['dzn_tab_test_options']);
$mismatchedReservation = $reservationRow(\Delnavazan\Platform\Core\Application\CanonicalContinuationRule::REOPEN_RULE_VERSION, 'active', $future);
$mismatchedReservation->starts_at_utc = '2026-05-08 11:00:00';
$require(!$validAggregate($mismatchedReservation), 'A re-open must keep the case\'s authorised slot interval');

// The three recovery commands on a completed introduction: resume, attest the historical
// occurrence and move the first regular class.
$require(str_contains($controller, 'resume_enrolment') && str_contains($controller, 'attest_intro_occurrence') && str_contains($controller, 'move_first_class'), 'The Academy controller must own the three recovery commands');
$require(str_contains($view, 'dzn-academy-resume') && str_contains($view, 'dzn-academy-move-first-class') && str_contains($view, 'dzn-academy-attest-occurrence'), 'The three recovery dialogs must render in place');
$require(str_contains($view, 'attemptHistory') && str_contains($view, 'dzn-academy-attempts'), 'The row must render the recovery attempt history');
$require(str_contains($service, 'resumeEligible') && str_contains($service, 'recentAttempts'), 'The read model must expose resume eligibility and the recent attempts');
$require(str_contains($commands, 'resumeEnrolment') && str_contains($commands, 'moveFirstClass') && str_contains($commands, 'attestIntroOccurrence'), 'The three recovery commands must own their command bodies');

echo "Academy tab contract passed\n";
