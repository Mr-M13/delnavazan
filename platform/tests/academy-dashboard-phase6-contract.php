<?php
/**
 * Phase 6 integration and regression contract for the Academy dashboard.
 *
 * This is integration/regression only. It locks the full Academy workflow composition, the
 * permission matrix for every Academy action and Inspect entry (direct URL, manual id, related
 * navigation and copy), the Brisbane/Tehran and DST-sensitive boundaries, responsive/keyboard/focus
 * behaviour, the explicit unavailable/empty states, and the proof that no test claims duplicate
 * records, false attendance or notification delivery without evidence.
 */
$root = dirname(__DIR__);
$repo = dirname(__DIR__, 2);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$readRepo = static fn(string $path): string => (string) file_get_contents($repo . '/' . $path);
$require = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$view = $read('src/Admin/View/AcademyTabView.php');
$overview = $read('src/Admin/Controller/AcademyOperationsController.php');
$controller = $read('src/Admin/Controller/AcademyTabController.php');
$ledger = $read('src/Core/Application/AcademyTabReadService.php');
$snapshot = $read('src/Core/Application/AcademySnapshotReadService.php');
$detail = $read('src/Core/Application/AcademyClassDetailReadService.php');
$classCommands = $read('src/Core/Application/AcademyClassCommandService.php');
$introCommands = $read('src/Core/Application/AcademyIntroCommandService.php');
$quick = $read('src/Core/Application/AcademyQuickActionService.php');
$diagnostics = $read('src/Core/Application/Diagnostics/RecordDiagnosticsReadService.php');
$diagnosticsController = $read('src/Admin/Controller/RecordDiagnosticsController.php');
$diagnosticsView = $read('src/Admin/View/RecordDiagnosticsView.php');
$report = $read('src/Core/Application/Diagnostics/RecordDiagnosticsReport.php');
$registry = $read('src/Core/Application/PermissionRegistry.php');
$js = $read('src/Admin/Assets/academy-tab.js');
$css = $read('src/Admin/Assets/admin.css');
$unit = $read('tests/academy-dashboard-phase6-unit.php');
$uiUnit = $read('tests/academy-dashboard-phase6-ui-unit.js');
$timezoneUnit = $read('tests/academy-timezone-unit.js');
$runtime = $read('tests/academy-dashboard-phase6-runtime.php');
$runtimeScript = $readRepo('platform/runtime/bin/run-academy-dashboard-phase6-runtime.sh');
$enrolmentRuntime = $read('tests/academy-enrolment-runtime.php');
$snapshotRuntime = $read('tests/academy-snapshot-runtime.php');
$rebookRuntime = $read('tests/academy-rebook-runtime.php');
$diagnosticsRuntime = $read('tests/record-diagnostics-runtime.php');

// ---------------------------------------------------------------------------
// 1. End-to-end Academy workflow composition and safe disposable runtime.
// ---------------------------------------------------------------------------
$require(str_contains($runtimeScript, 'set -euo pipefail') && str_contains($runtimeScript, 'source "$(dirname "$BASH_SOURCE")/common.sh"'), 'The Phase 6 runtime runner must be guarded and use the shared disposable helpers');
$require(str_contains($runtimeScript, 'run-fresh-install.sh') && str_contains($runtimeScript, 'DZN_ACADEMY_PHASE6_RUNTIME=authority') && str_contains($runtimeScript, 'academy-dashboard-phase6-runtime.php') && str_contains($runtimeScript, 'Academy dashboard Phase 6 runtime: PASS'), 'The runtime runner must provision a fresh disposable stack, execute the Phase 6 runtime and report PASS');
$require(str_contains($runtime, "getenv('DZN_ACADEMY_PHASE6_RUNTIME') !== 'authority'") && str_contains($runtime, "array('local', 'development')"), 'The runtime must fail closed outside its explicit disposable local environment');
$require(str_contains($runtime, 'pre_http_request') && str_contains($runtime, 'pre_wp_mail') && !str_contains($runtime, 'curl_exec') && !str_contains($runtime, 'wp_remote_'), 'The E2E runtime must be offline and synthetic only');
foreach (array(
    'empty state' => array('emptyIntros', 'emptyEnrolments', 'emptySnapshot', 'Unavailable'),
    'invalid input' => array('missing staff reason must be refused', 'An invalid create must not leave a booking request behind'),
    'create intro' => array('AcademyIntroCommandService', "->create(\$studentId", 'duplicate create command must replay'),
    'coordinate' => array('->allocate(', 'intro_teacher_allocated', 'rescheduled Student notice'),
    'deliver and complete' => array('recordTeacherOutcome', "state === 'prepared'", 'post_intro_invitation'),
    'enrol' => array('AcademyIntroCommandService', 'startEnrolment', 'PostIntroContinuationService'),
    'payment and activation' => array('CommercialPaymentService', "->ingest(", 'PostIntroActivationWorker::runJob', 'No Term may exist before verified payment'),
    'Term and class activation' => array("COUNT(*) FROM {\$p}canonical_lesson_schedule_versions", '12', 'duplicate Term', 'duplicate Enrolment'),
    'Academy read and snapshot' => array('AcademyTabReadService', 'AcademySnapshotReadService', 'converted introduction must leave the introduction ledger', 'conversion', '100%'),
    'attendance' => array('AcademyClassCommandService', 'changeAttendance', 'awaiting outcome, never completed', 'idempotent', 'one case, one claim and one delivered outcome'),
    'renewal' => array('RecurringEnrolmentService', 'RenewalCycleService', 'openCycle', 'activateManualGuarantee', 'requirePayment', 'CollectionIntentService', 'confirmCollection', "['state'] ?? '') === 'collected'"),
    'permission denied' => array('Unauthorized', 'denied create', 'denied attendance', 'denied Term', 'direct Inspect id'),
    'Inspect' => array('RecordDiagnosticsReadService', 'summary(', 'markdown(', 'must not leak the Student contact address'),
    'no duplicates' => array('no duplicate records', 'attendance_cases', 'renewal_cycles'),
    'no false attendance or notification overclaim' => array('Queued notices must never report delivery confirmed', 'must never over-claim notification delivery', 'must not claim attendance or delivery'),
) as $stage => $needles) {
    foreach ($needles as $needle) {
        $require(str_contains($runtime, $needle), 'The E2E runtime must cover ' . $stage . ' (' . $needle . ')');
    }
}
$require(str_contains($runtime, 'A partial provider failure must keep its controlled error code') && str_contains($runtime, 'canonical provisioning must still commit'), 'The runtime must keep provider partial failure separate from canonical provisioning');
// Existing focused runtimes remain the conflict/partial/historical regression proofs.
$require(str_contains($snapshotRuntime, 'the forced schedule refusal must be reported as partial success') && str_contains($snapshotRuntime, 'a changed Term evidence reference must be refused'), 'The existing snapshot runtime must keep its partial-success and replay-conflict regressions');
$require(str_contains($enrolmentRuntime, 'A conflicting replacement must be refused') && str_contains($enrolmentRuntime, 'A legacy enrolment must stay readable') && str_contains($enrolmentRuntime, 'An ended class may take attendance actions but not be rescheduled'), 'The existing enrolment runtime must keep its conflict, legacy and action-state regressions');
$require(str_contains($rebookRuntime, 'A paid-original refusal must not create a request') && str_contains($rebookRuntime, 'A rejected replacement must not create a request') && str_contains($rebookRuntime, 'A Teacher-occupied replacement must be refused'), 'The existing rebook runtime must keep its permission, duplicate and conflict regressions');
$require(str_contains($diagnosticsRuntime, 'A term-only actor must be refused the class, not shown an empty report') && str_contains($diagnosticsRuntime, 'Phase 6 record types must be refused'), 'The existing diagnostics runtime must keep its direct-id and out-of-scope refusals');
$require(!preg_match('/\b(CREATE\s+TABLE|ALTER\s+TABLE|DROP\s+TABLE)\b/i', $runtime . $unit), 'Phase 6 tests must not add or alter schema');

// ---------------------------------------------------------------------------
// 2. Academy action permission matrix: view gates and server gates agree.
// ---------------------------------------------------------------------------
$require(str_contains($controller, 'if (!current_user_can(self::CAP))') && str_contains($controller, 'check_admin_referer(self::ACTION)') && str_contains($controller, 'wp_safe_redirect'), 'Academy commands must keep the page capability, nonce and safe redirect');
foreach (array(
    'create_intro', 'cancel_intro', 'reschedule_intro', 'allocate_intro', 'rebook_intro', 'match_intro',
    'start_enrolment', 'resend_payment_link', 'decline_continuation', 'reopen_continuation',
    'class_absent', 'class_cancel_lesson', 'class_reschedule', 'class_attendance',
    'create_class', 'create_direct_renewal', 'create_instrument', 'send_direct_payment_link',
) as $operation) {
    $require(str_contains($controller, $operation) || str_contains($controller, "'" . $operation . "'"), 'The controller must route the Academy operation: ' . $operation);
}
$require(str_contains($introCommands, 'if (!current_user_can(self::CANCEL_CAP))') && str_contains($introCommands, 'foreach (self::OVERRIDE_CAPS as $capability)') && str_contains($introCommands, 'private static function requireAll(array $capabilities)'), 'Intro commands must enforce each declared capability server-side');
$require(str_contains($introCommands, 'self::requireAll(self::MATCH_CAPS)') && str_contains($introCommands, 'self::requireAll(self::ENROLMENT_CAPS)') && str_contains($introCommands, "self::DECLINE_CAPS[0]"), 'Manual match, enrolment and continuation rebook must enforce their own complete capabilities');
$require(str_contains($classCommands, 'current_user_can(self::CANCEL_CAP) && current_user_can(self::RESCHEDULE_CAP)') && str_contains($classCommands, 'if (!current_user_can(self::ATTENDANCE_CAP))') && str_contains($classCommands, 'if (!current_user_can(self::ABSENT_CAP))'), 'Class commands must enforce both cancellation capabilities, attendance review and delivery authority');
$require(str_contains($quick, 'if (!current_user_can($capability)) throw new \RuntimeException') && str_contains($quick, 'public static function canCreateClass()'), 'Quick actions must enforce their capability sets server-side');
$require(str_contains($view, "if (\$canOverride) echo '<div class=\"dzn-academy-section__actions\">") && str_contains($view, 'if ($canCancel) {') && str_contains($view, 'if ($canManualMatch) {'), 'Introduction actions must only render when their capability predicate is true');
$require(str_contains($view, 'if (!empty($completion[\'start\']))') && str_contains($view, 'if (!empty($completion[\'resend\']))') && str_contains($view, 'if (!empty($completion[\'decline\']))') && str_contains($view, 'if ($canRebook)') && str_contains($view, '$canReopen && !empty($row[\'reopen_eligible\'])'), 'Completed, rebook and reopen controls must be capability-gated');
$require(str_contains($view, "if (!empty(\$actions['absent']) && !empty(\$class['can_absent']))") && str_contains($view, "if (!empty(\$actions['attendance']) && !empty(\$class['can_change_attendance']))") && str_contains($view, "if (!empty(\$actions['reschedule']) && !empty(\$class['can_reschedule']))") && str_contains($view, "if (!empty(\$actions['cancel']) && !empty(\$class['can_cancel']))"), 'Every class action button must require both the capability and the class state');
$require(str_contains($view, "current_user_can('dzn_manage_students')") && str_contains($view, "current_user_can('dzn_access_teacher_operations')"), 'Student and Teacher profile links must only render when the actor may open that route');
$require(str_contains($view, 'SupportViewController::button(') && str_contains($view, "AcademyTabController::inspectUrl('lesson'") && str_contains($view, "AcademyTabController::inspectUrl('term'"), 'Support and Inspect controls must reuse their capability-checked seams');

// Inspect entry, sections, related navigation and copy.
$require(str_contains($diagnosticsController, 'if (!current_user_can(self::CAP)) wp_die') && str_contains($diagnosticsController, 'RecordDiagnosticsContext::verify('), 'Inspect must check the entry capability and signed context');
$require(str_contains($diagnosticsController, 'public static function inspectUrl(') && str_contains($diagnosticsController, "if (!\$service->canOpen(\$aggregate)) return '';"), 'The Inspect filter must return no URL for an actor who cannot open the record, even if an earlier filter set one');
$require(str_contains($diagnostics, 'if (!$this->canOpen($type)) throw new \RuntimeException(\'Unauthorized\')') || str_contains($diagnostics, 'public function assertCanOpen(string $type)'), 'The Inspect read must re-check record capabilities on every request');
$require(!str_contains($diagnostics, "'dzn_access_enrolment_workspace'"), 'Inspect record entry must not use the navigation-only workspace meta cap, which maps to broad primitives and would widen Class to Term access');
$require(str_contains($diagnostics, "'dzn_manage_canonical_attendance_review'") && str_contains($diagnostics, "'kind' => 'attendance'") && !str_contains($diagnostics, "'reason' => self::ATTENDANCE_CAP"), 'The related Attendance review link must require the route capability, not the evidence-read capability');
$require(str_contains($diagnostics, "if (current_user_can('dzn_manage_lessons'))") && !str_contains($diagnostics, "current_user_can('dzn_manage_lessons') || current_user_can('dzn_manage_canonical_lessons')"), 'Related Class links must require the actual Classes route capability');
$require(str_contains($diagnostics, 'relatedRow(') && str_contains($diagnostics, 'current_user_can($capability)') && str_contains($diagnostics, "'permitted' => \$permitted"), 'Related navigation must remain capability-checked');
$require(str_contains($diagnostics, 'sourcePermission(') && str_contains($diagnostics, 'sourceFailure(') && str_contains($diagnostics, "'state' => 'conflict'"), 'Restricted, failed and integrity-conflict evidence must stay explicitly labelled');
$require(str_contains($diagnosticsController, 'check_admin_referer(self::ACTION_SECTION)') && str_contains($diagnosticsController, 'check_admin_referer(self::ACTION_REPORT)') && str_contains($diagnosticsController, '(new RecordDiagnosticsReadService())->markdown('), 'Lazy sections and copied/downloaded reports must verify their nonce and rebuild server-side under current permissions');
$require(str_contains($report, '## Sections omitted') && str_contains($report, 'omitted_sections') && str_contains($report, 'RecordDiagnosticsRedaction::issueDescription'), 'Copied reports must name omitted restricted sections and redact the issue description');
$require(str_contains($diagnosticsView, 'data-dzn-copy-report') && str_contains($diagnosticsView, 'Redacted Markdown report preview') && str_contains($diagnosticsView, 'readonly'), 'Copy must use the server-rebuilt report and render a read-only redacted preview');
$require(str_contains($registry, "array('dzn_view_canonical_attendance_review', 'dzn_manage_canonical_attendance_review')"), 'The delegated attendance permission must project both the evidence read and review capabilities');
$require(str_contains($unit, 'Permission matrix') && str_contains($unit, 'Inspect entry/section/related') && str_contains($unit,('canOpen')), 'The Phase 6 unit harness must cover the action and Inspect permission matrix');

// ---------------------------------------------------------------------------
// 3. Brisbane/Tehran timezone boundaries and DST-sensitive cases.
// ---------------------------------------------------------------------------
require_once $root . '/src/Core/Application/BookingAvailabilityPolicy.php';
require_once $root . '/src/Core/Application/AcademyClock.php';
require_once $root . '/src/Core/Application/CanonicalContinuationValidator.php';
require_once $root . '/src/Core/Application/CanonicalContinuationRule.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceRule.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceValidator.php';
require_once $root . '/src/Integrations/GoogleWorkspace/IntroAttendanceEvidenceService.php';
require_once $root . '/src/Core/Application/AcademySnapshotReadService.php';
$snapshotClass = \Delnavazan\Platform\Core\Application\AcademySnapshotReadService::class;
$utc = new DateTimeZone('UTC');
$now = new DateTimeImmutable('2026-12-12 18:00:00', $utc);
$brisbaneDay = $snapshotClass::dayBounds($now, new DateTimeZone('Australia/Brisbane'));
$tehranDay = $snapshotClass::dayBounds($now, new DateTimeZone('Asia/Tehran'));
$require($brisbaneDay['local_date'] === '2026-12-13' && $tehranDay['local_date'] === '2026-12-12', 'The same instant must resolve to different Brisbane and Tehran local days across midnight');
$require($brisbaneDay['start_utc'] === '2026-12-12 14:00:00' && $tehranDay['start_utc'] === '2026-12-11 20:30:00', 'Brisbane and Tehran day bounds must use their IANA offsets');
$sydneySpring = $snapshotClass::dayBounds(new DateTimeImmutable('2026-10-04 05:00:00', $utc), new DateTimeZone('Australia/Sydney'));
$sydneyFall = $snapshotClass::dayBounds(new DateTimeImmutable('2026-04-05 05:00:00', $utc), new DateTimeZone('Australia/Sydney'));
$require(strtotime($sydneySpring['end_utc'] . ' UTC') - strtotime($sydneySpring['start_utc'] . ' UTC') === 23 * 3600, 'A Sydney spring-forward day must be 23 hours');
$require(strtotime($sydneyFall['end_utc'] . ' UTC') - strtotime($sydneyFall['start_utc'] . ' UTC') === 25 * 3600, 'A Sydney fall-back day must be 25 hours');
$require($snapshotClass::renewalState('2026-12-20 13:00:00', $now, new DateTimeZone('Australia/Brisbane'))['key'] === 'ending', 'The 7-day Brisbane boundary must be Ending');
$require($snapshotClass::renewalState('2026-12-20 13:00:00', $now, new DateTimeZone('Asia/Tehran'))['key'] === 'almost_ending', 'The same instant on the Tehran calendar must be the 8-day Almost ending boundary');
$require($snapshotClass::renewalState('2026-12-21 13:00:00', $now, new DateTimeZone('Australia/Brisbane'))['key'] === 'almost_ending', 'The 8-day Brisbane boundary must be Almost ending');
$require($snapshotClass::renewalState('2026-12-21 14:00:00', $now, new DateTimeZone('Australia/Brisbane'))['key'] === 'almost_ending', 'A Term nine local days out is still Almost ending');
$require($snapshotClass::renewalState('2027-01-11 13:00:00', $now, new DateTimeZone('Australia/Brisbane'))['key'] === 'none', 'A Term 29 local days out carries no renewal band');
$require($snapshotClass::renewalState('2026-12-13 13:00:00', $now, new DateTimeZone('Australia/Brisbane'))['key'] === 'ending', 'A Term ending later today is Ending');
$require($snapshotClass::renewalState('2026-12-12 17:00:00', $now, new DateTimeZone('Australia/Brisbane'))['key'] === 'closed', 'A Term past its exact end instant is Closed / overdue');
$require(str_contains($timezoneUnit, 'Sydney spring-forward gap') && str_contains($timezoneUnit, 'Sydney repeated autumn hour') && str_contains($timezoneUnit, 'New York repeated autumn hour') && str_contains($timezoneUnit, 'March Tehran must stay on +03:30') && str_contains($timezoneUnit, 'September Tehran must keep the same +03:30 offset'), 'The timezone JS unit must cover Brisbane/Tehran and DST gap/fold boundaries');
$require(str_contains($unit, 'DST calendar arithmetic') && str_contains($unit, 'Sydney DST-week calendar day count must be 8') && str_contains($unit, 'A saved DST zone policy must be honoured'), 'The PHP unit harness must cover DST calendar arithmetic and policy warnings');
$require(!str_contains($overview, "'Brisbane calendar day'") && str_contains($overview, "\$academyClockZone . ' calendar day'"), 'The snapshot Today label must show the saved Academy zone, not a hardcoded Brisbane label when the policy differs');
$require(str_contains($snapshot, 'The saved Academy timezone policy is missing or invalid') && str_contains($snapshot, "', not ' . self::EXPECTED_ACADEMY_ZONE"), 'An unrecorded or non-Brisbane policy must remain an explicit warning');

// ---------------------------------------------------------------------------
// 4. Responsive, keyboard and focus behaviour.
// ---------------------------------------------------------------------------
$require(substr_count($view, 'aria-haspopup="dialog"') >= 4 && substr_count($view, '<dialog id="dzn-academy-') >= 15, 'Commands must open native in-page dialogs with aria-haspopup');
$require(str_contains($view, 'aria-labelledby="dzn-academy-') && str_contains($view, 'required'), 'Dialogs must be labelled and mark their required fields');
foreach (array('Coordination', 'New introductions', 'Completed introductions', 'Not converted introductions', 'Enrolments') as $region) {
    $require(str_contains($view, 'role="region" aria-label="' . $region . '" tabindex="0"'), 'Each Academy table must be a keyboard-scrollable labelled region: ' . $region);
}
$require(substr_count($view, 'aria-sort="') >= 1 && str_contains($view, 'aria-label="' . "'" . ' . esc_attr($ariaLabel)'), 'Sortable headers must expose aria-sort and an accessible label');
$require(str_contains($view, "data-dzn-academy-toggle=\"") && str_contains($view, 'aria-expanded="false"') && str_contains($view, 'aria-controls="'), 'The enrolment class expansion must be a keyboard button with aria-expanded and aria-controls');
$require(str_contains($view, 'role="img" aria-label="') && str_contains($view, 'dzn-academy-progress__legend'), 'Each of the 12 session indicators must expose accessible text and a visible legend');
$require(str_contains($view, 'role="status"') && str_contains($view, 'role="alert"') && str_contains($diagnosticsView, 'aria-live="polite"'), 'Async/empty/error statuses must be announced without relying on colour');
$require(!preg_match('/tabindex="[1-9]/', $view . $diagnosticsView) && !str_contains($view, 'onclick=') && !str_contains($js, 'window.open'), 'Keyboard order must not use positive tabindex, inline click handlers or pop-up windows');
$require(str_contains($js, "dialog.showModal()") && str_contains($js, 'first.focus()') && str_contains($js, "event.target.closest('[data-dzn-academy-close]')") && str_contains($js, 'event.target === dialog'), 'Dialogs must open modally, focus the first field and close by control or backdrop');
$require(str_contains($js, "form.getAttribute('data-dzn-academy-submitting') === '1'") && str_contains($js, 'event.preventDefault()') && str_contains($js, 'pageshow'), 'Double-submit protection must prevent a duplicate submit and reset after browser restore');
$require(str_contains($js, 'aria-expanded') && str_contains($js, 'removeAttribute(\'hidden\')') && str_contains($js, "closest('[data-dzn-academy-copy]')"), 'Disclosure toggles and copy controls must keep keyboard-visible ARIA state');
$require(str_contains($css, ':focus-visible') && str_contains($css, '@media (max-width: 782px)') && str_contains($css, '.dzn-academy-tablewrap { overflow-x: auto; }'), 'Academy CSS must keep focus-visible, a tablet breakpoint and contained table overflow');
$require(str_contains($css, '.dzn-academy-table thead { display: none; }') && str_contains($css, '.dzn-academy-dialog__grid { grid-template-columns: 1fr; }') && str_contains($css, '.dzn-academy-snapshot { grid-template-columns: 1fr; }'), 'The compact layout must stack snapshot cards, dialog grids and mobile table rows');
$require(str_contains($uiUnit, 'Opening a dialog must focus its first visible input') && str_contains($uiUnit, 'A duplicate submit must be prevented') && str_contains($uiUnit, 'The enrolment disclosure toggles hidden and aria-expanded together') && str_contains($uiUnit, 'Timezone switch must preserve the instant across midnight'), 'The Phase 6 UI harness must exercise focus, duplicate submit, disclosure and timezone conversion in the shipped script');
$require(str_contains($uiUnit, 'A DST gap source wall clock must clear the date and time') && str_contains($uiUnit, 'WhatsApp link must prefill the reviewed message') && str_contains($uiUnit, 'Copy must place the composed message on the clipboard'), 'The UI harness must cover DST clearing and no-send WhatsApp composition');

// ---------------------------------------------------------------------------
// 5. Failure honesty, empty states, duplicate safety, attendance and notifications.
// ---------------------------------------------------------------------------
$require(str_contains($ledger, 'public function lastReadHealth()') && str_contains($ledger, "'enrolment_ledger'") && str_contains($ledger, "'term_lessons'") && str_contains($ledger, "'next_classes'") && str_contains($ledger, "'enrolment_classes'"), 'The enrolment ledger must publish read health for its base and dependent queries');
$require(str_contains($ledger, "'term_available' =>") && str_contains($ledger, "'term_lessons_available' =>") && str_contains($ledger, "'next_class_available' =>") && str_contains($ledger, "'classes_available' =>"), 'Every dependent enrolment read must carry an availability flag');
$require(str_contains($controller, 'lastReadHealth()') && str_contains($view, "enrolmentUnavailable") && str_contains($view, 'The enrolment source could not be read. This is not a valid empty result') && str_contains($view, 'Some enrolment evidence could not be read and is shown as unavailable, never as an empty result.'), 'A failed enrolment read must render as unavailable, never as No running enrolments');
$require(str_contains($view, 'Term unavailable') && str_contains($view, 'Term progress unavailable') && str_contains($view, 'Next class unavailable') && str_contains($view, 'Classes unavailable') && str_contains($view, 'Funding unavailable'), 'Partial enrolment read failures must label each unavailable field instead of showing false empties');
$require(str_contains($detail, 'private array $sourceFailures') && str_contains($detail, "\$this->sourceFailures['attendance']") && str_contains($detail, "\$this->sourceFailures['meet']") && str_contains($detail, "\$this->sourceFailures['calendar']") && str_contains($detail, "\$this->sourceFailures['recording']") && str_contains($detail, "\$this->sourceFailures['notifications']"), 'Every class-detail query failure must be explicit and isolated');
$require(str_contains($view, 'Delivery evidence unavailable.') && str_contains($view, 'Absence evidence unavailable.') && str_contains($view, 'Attendance evidence unavailable.') && str_contains($view, 'Recording evidence unavailable.') && str_contains($view, 'Notification evidence unavailable.'), 'Failed class evidence sources must never render as valid empty values');
$require(str_contains($snapshot, 'LEFT JOIN {$p}accepted_service_arrangements psa ON psa.id=pe.accepted_service_arrangement_id') && str_contains($snapshot, 'psa.booking_request_id={$outcomeAlias}.booking_request_id') && str_contains($snapshot, 'pcc.enrolment_id IS NULL'), 'The snapshot paid lineage must accept the real converted Enrolment through its same-booking accepted Service Arrangement when the optional continuation-case Enrolment link was not populated');
$require(str_contains($ledger, 'function awaitingRows(') && str_contains($ledger, 'function enrichRows(') && str_contains($view, 'No requests are waiting for coordination.') && str_contains($view, 'No upcoming introductions.') && str_contains($view, 'No completed introductions are waiting for payment or activation.') && str_contains($view, 'No running enrolments.') && str_contains($view, 'No introductions here.'), 'Each Academy section must keep its own explicit empty state');
$require(str_contains($unit, 'A failed base enrolment query must surface read_health as unavailable') && str_contains($unit, 'A failed Term read must mark the row Term unavailable') && str_contains($unit, 'A failed attendance query must never look like no case'), 'The unit harness must prove ledger and class-detail failure honesty');
$require(str_contains($unit, '1199 seconds of co-presence must not qualify as attendance') && str_contains($unit, '1200 seconds of co-presence is the canonical attendance threshold') && str_contains($unit, 'Automatic completion alone is not attendance') && str_contains($unit, 'Administrative completion alone is not attendance'), 'The unit harness must keep the no-false-attendance proof');
$require(str_contains($unit, 'A non-delivery status must not be labelled delivered') && str_contains($unit, 'An unavailable notification source must never show confirmed') && str_contains($unit, 'The first matching event row must not be skipped'), 'The unit harness must keep the no-notification-over-claim proof');
$require(str_contains($introCommands, 'SELECT GET_LOCK') && str_contains($introCommands, "SET TRANSACTION ISOLATION LEVEL READ COMMITTED") && str_contains($introCommands, 'replayRebook('), 'The atomic rebook command and replay path must remain intact');
$require(str_contains($classCommands, 'releaseWithinTransaction(') && str_contains($classCommands, 'cancelWithinTransaction(') && str_contains($classCommands, '->rollback()'), 'Atomic class cancellation and rollback must remain intact');
$require(!str_contains($runtime, 'wp_delete_post') && !str_contains($runtime, 'TRUNCATE ') && !str_contains($runtime, 'DELETE FROM'), 'The E2E runtime must prove state transitions without deleting or truncating records');

echo "Academy dashboard Phase 6 contract passed\n";
