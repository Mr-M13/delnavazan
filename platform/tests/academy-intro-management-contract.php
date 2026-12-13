<?php
/**
 * Source contract for Academy Phase 3 — introduction management.
 *
 * It locks the three intro tables, the evidence they show, the distinct manual-match and
 * Teacher-reallocation authorities, the existing Support View and Inspect seams, and the
 * transactional rebook. It does not replace the MariaDB rebook runtime, which proves the
 * rollback and one-winner behaviour against the real schema.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$require = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$service = $read('src/Core/Application/AcademyTabReadService.php');
$view = $read('src/Admin/View/AcademyTabView.php');
$controller = $read('src/Admin/Controller/AcademyTabController.php');
$commands = $read('src/Core/Application/AcademyIntroCommandService.php');
$sort = $read('src/Core/Application/AcademyTableSort.php');
$js = $read('src/Admin/Assets/academy-tab.js');
$css = $read('src/Admin/Assets/admin.css');
$notifications = $read('src/Core/Application/NotificationDeliveryStatusReadService.php');

// The three requested tables, each with its own empty state.
foreach (array('coordinationSection', 'newIntroSection', 'completedSection') as $method) {
    $require(str_contains($view, 'private static function ' . $method . '('), 'Missing Academy intro table: ' . $method);
}
$require(str_contains($view, 'Coordination <span'), 'The unconfirmed queue must be called Coordination');
$require(str_contains($view, 'New introductions <span'), 'Confirmed upcoming introductions must be New introductions');
$require(str_contains($view, 'Completed introductions <span'), 'Delivered introductions must be Completed introductions');
$require(str_contains($view, 'No requests are waiting for coordination.'), 'The Coordination table needs its own empty state');
$require(str_contains($view, 'No upcoming introductions.'), 'The New introductions table needs its own empty state');
$require(str_contains($view, 'No completed introductions are waiting for payment or activation.'), 'The Completed introductions table needs its own empty state');
$require(!str_contains($view, 'private static function introSection('), 'The old mixed introduction table must be gone');

// Coordination evidence.
$require(str_contains($service, 'function requestedTimes(') && str_contains($service, 'booking_request_requested_times'), 'Up to three requested times must come from the booking-request ledger');
$require(str_contains($service, 'count($times[$requestId] ?? array()) >= 3'), 'The requested-time read must be bounded to three');
$require(str_contains($service, 'historicalIntroCounts(') && str_contains($service, "'prior_intro_label'"), 'The Student cell must show the historical introduction count');
$require(str_contains($service, "'account_state_label'") && str_contains($service, 'student_account_claim_invitations'), 'Account activation must come from the claim/principal authority');
$require(str_contains($service, "'recording_consent_label'") && str_contains($service, 'hasExplicitStudentRecordingDecision('), 'Recording consent must come from the recording decision authority');
$require(str_contains($service, "'urgency_rank'") && str_contains($service, 'coordinationUrgency('), 'Coordination must carry an urgency/date order');
$require(str_contains($service, 'bookingIntake(') && str_contains($service, "'offer_history'"), 'Offer/candidate history must reuse EnrolmentWorkspaceReadService::bookingIntake()');
$require(!str_contains($service, 'booking_allocation_offers o2'), 'The Academy must not add a parallel offer-history projection');
$require(str_contains($view, 'Offer history:'), 'The Coordination row must render the shared offer history');
$require(str_contains($view, 'Manual match'), 'An unconfirmed request must offer the manual match action');

// New introductions evidence.
$require(str_contains($service, "'meet_classroom_state'") && str_contains($service, 'function meetState('), 'Meet projection state must be explicit');
$require(str_contains($service, "'delivery_evidence'") && str_contains($service, 'NotificationDeliveryStatusReadService'), 'Confirmation evidence must reuse the notification status read');
$require(str_contains($service, "'reminder_evidence'") && str_contains($service, 'function reminderEvidence('), 'The intro reminder evidence must distinguish sent, due-unsent and not-due');
$require(str_contains($service, 'delivery_confirmed') && str_contains($service, "=== NotificationDeliveryStatusReadService::DELIVERY_CONFIRMED"), 'Confirmed delivery must require delivery evidence');
$require(!str_contains($service, "state='handed_off'") || str_contains($service, 'not confirmed'), 'A transport hand-off must never be presented as delivery');
$require(str_contains($service, "'label' => 'Evidence unavailable'") && str_contains($service, "'notification_evidence_available'"), 'A failed notification source must be distinguishable from valid empty or missing evidence');
$require(str_contains($service, "'requested_times_available'") && str_contains($view, 'Requested times unavailable'), 'An unavailable requested-time source must not read as no requested time');
$require(str_contains($service, "'term_available'") && str_contains($view, 'Term unavailable'), 'An unavailable Term source must not read as no Term yet');
$require(str_contains($service, "'reason' => 'restricted'") && str_contains($view, 'Offer history unavailable for your role'), 'A restricted offer-history source must be distinct from a valid empty history');
$require(str_contains($notifications, "'available'") && str_contains($notifications, 'source_unavailable'), 'The notification status read must publish whether its source was actually read');
$require(str_contains($service, "'intro_ledger'") && str_contains($service, "'coordination_ledger'"), 'A failed base query must be marked unavailable at its section source');
$require(str_contains($view, 'dzn-academy-empty--unavailable') && str_contains($view, 'not a valid empty result'), 'A failed base query must never render as a valid empty table');
$require(str_contains($service, "'golden_hour'") && str_contains($service, 'effectiveBonusAt('), 'Golden hour must reuse the existing global Iran policy');
$require(str_contains($service, 'GoldenHourCalculator::eligibility(') && str_contains($service, 'percentageLabel('), 'The golden-hour badge must test the real window and print basis points as a percentage');
$require(str_contains($service, 'array_key_exists($start, $cache)') && !str_contains($service, 'array_key_exists($day, $cache)'), 'Golden-hour policy must resolve and cache at the class start instant, not a shared day or the read time');
$require(str_contains($view, "array('Teacher'") && str_contains($view, "array('Student'") && str_contains($view, "array('Academy'"), 'Every booked/class time must render the Teacher, Student and Academy clocks');
$require(str_contains($view, "self::sortHead('intro', 'course', 'Course'"), 'The tables must show the Course, not only the instrument');
$require(str_contains($view, "self::sortHead('intro', 'student', 'Student'") && str_contains($view, "self::sortHead('intro', 'booked'"), 'Student and booked/class time must remain sortable');

// Completed introductions evidence.
$require(str_contains($service, "'term_reference'") && str_contains($service, "'expiry_label'"), 'Completed introductions must carry Term and expiry remaining');
$require(str_contains($service, "'payment_link_evidence'") && str_contains($service, "'pending_amount_label'"), 'Completed introductions must carry payment-link and pending-amount evidence');
$require(str_contains($service, 'offer_amount_due_minor') && str_contains($service, 'settlement_amount_minor'), 'Pending amount must be the recorded obligation less settlements');
$require(str_contains($view, "self::sortHead('intro', 'term', 'Term'") && str_contains($view, "self::sortHead('intro', 'expiry', 'Expiry'"), 'Term and expiry must be present columns');
$require(!str_contains($view, 'data-dzn-academy-open="extend') && !str_contains($view, 'name="extend') && !str_contains($commands, 'function extendExpiry(') && !str_contains($commands, 'extend_expiry'), 'Phase 3 must not invent an Extend expiry action');
$require(str_contains($view, 'Reissue link'), 'The completed row must reuse the payment-link reissue command');
$require(str_contains($view, 'Send message') && str_contains($view, 'NotificationCopyResolver::message('), 'Send Message must reuse the existing template authority');
$require(str_contains($view, "'post_intro.invitation.student'") && str_contains($view, "'whatsapp'"), 'Send Message must target the reviewed continuation template');
$require(!str_contains($view, 'wp_mail(') && !str_contains($commands, 'sendEventOnce') && !str_contains($commands, 'MetaWhatsAppAdapter'), 'Phase 3 must not add a notification transport');

// Manual match and Teacher reallocation are distinct authorities.
$require(str_contains($commands, 'public const MATCH_CAPS') && str_contains($commands, 'function manualMatch('), 'Manual match must be a first-class Academy command');
$require(str_contains($commands, 'AdministratorBookingMatchService') && str_contains($commands, '->confirm('), 'Manual match must use the existing matching authority');
$require(str_contains($controller, "'match_intro'") && str_contains($view, '<dialog id="dzn-academy-match"'), 'Manual match must be an in-page Academy command');
$require(str_contains($view, 'data-dzn-academy-open="match"') && str_contains($view, 'data-dzn-academy-requested-time'), 'The manual match dialog must choose one of the requested times');
$require(str_contains($js, "operation === 'match'"), 'The Academy script must populate the manual match dialog');
$allocateStart = strpos($commands, 'public function allocate(');
$allocateEnd = strpos($commands, 'Coordinate one unconfirmed request by matching it to a Teacher');
$require($allocateStart !== false && $allocateEnd !== false && $allocateEnd > $allocateStart, 'The allocate command must have a bounded body');
$allocateBody = substr($commands, $allocateStart, $allocateEnd - $allocateStart);
$require(!str_contains($allocateBody, 'AdministratorBookingMatchService') && !str_contains($allocateBody, 'function manualMatch('), 'Teacher reallocation must not run the manual-match authority');
$require(str_contains($view, 'Allocate Teacher'), 'The existing-confirmation action must be labelled Allocate Teacher');

// Person links, Support View and a bounded Inspect seam.
$require(str_contains($view, 'admin.php?page=dzn-student&id='), 'Student names must link to the existing Student route');
$require(str_contains($view, 'admin.php?page=dzn-teachers-menu&id='), 'Teacher names must link to the existing Teacher route');
$require(str_contains($view, 'SupportViewController::button(') && str_contains($view, "'student'"), 'Support view must reuse the guarded Support View control');
$require(str_contains($controller, 'dzn_record_inspect_url') && str_contains($controller, 'function inspectUrl('), 'Inspect must be a bounded filter seam, not a dead-end route');
$require(str_contains($view, 'AcademyTabController::inspectUrl('), 'The row must render Inspect only when the seam supplies a URL');

// Atomic rebook: one transaction, one named lock, stable replay key, no destructive pre-step.
$require(str_contains($commands, 'SELECT GET_LOCK') && str_contains($commands, 'RELEASE_LOCK'), 'Rebook must serialize the same request with a database lock');
$require(str_contains($commands, "SET TRANSACTION ISOLATION LEVEL READ COMMITTED") && str_contains($commands, "START TRANSACTION") && str_contains($commands, "ROLLBACK") && str_contains($commands, "COMMIT"), 'Rebook must own one transaction');
$require(str_contains($commands, 'createWithinTransaction('), 'Rebook must create the replacement inside the transaction');
$require(str_contains($commands, 'cancelWithinTransaction('), 'Rebook must cancel the original inside the transaction');
$require(str_contains($commands, 'stopContinuationAsAdministratorWithinTransaction('), 'Rebook must close the continuation inside the transaction');
$require(str_contains($commands, 'expireWithinTransaction('), 'Rebook must expire the unpaid plan inside the transaction');
$require(str_contains($commands, 'replayRebook(') && str_contains($commands, 'rebookAuditDigest('), 'A duplicate/concurrent retry must replay the one committed replacement');
$require(str_contains($commands, 'assertContinuationRebookable(') && str_contains($commands, 'DECLINE_CAPS'), 'A completed rebook must require the continuation capability');
$require(str_contains($commands, 'resumeProjection('), 'Provider projection must be deferred until after commit');
$require(!str_contains($commands, 'DELETE FROM') && !str_contains($commands, 'wp_delete_post'), 'Rebook must archive by state, never delete the previous introduction');
$require(!str_contains($commands, 'discardCreatedRequest'), 'Rebook must roll back, not compensate a committed partial replacement');

// The read service stays read-only and every identifier is prepared.
$require(!preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i', $service), 'The Academy read service must not write');
$require(str_contains($service, '$wpdb->prepare('), 'Identifiers and limits must be prepared');
$require(str_contains($service, 'privacy_erased_at IS NULL'), 'Privacy-erased introductions must never render');

// The script must keep the in-page command discipline.
$require(str_contains($js, 'showModal()') && !str_contains($view, 'window.open'), 'Academy commands must stay in-page');
$require(str_contains($css, '.dzn-academy-requested') && str_contains($css, '.dzn-academy-evidence'), 'The new evidence cells need scoped styles');

echo "Academy intro management contract passed\n";
