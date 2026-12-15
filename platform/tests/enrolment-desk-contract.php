<?php
/**
 * Source contract for the Enrolment Desk, slice 1.
 *
 * The Desk is deliberately read-only: it projects the existing booking/term records and links
 * to the one authority that changes each step. This contract pins that shape so a later slice
 * cannot quietly grow a second implementation of a command, a write, or a new status store.
 */
$root = dirname(__DIR__);
$repo = dirname($root);
$read = static function (string $path) use ($root, $repo): string {
    $file = $root . '/' . ltrim($path, '/');
    if (!is_file($file)) $file = $repo . '/' . ltrim($path, '/');
    if (!is_file($file)) throw new RuntimeException('Missing source file: ' . $path);
    return (string) file_get_contents($file);
};
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$contains = static function (string $haystack, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($haystack, $needle), $message . ': ' . $needle);
};
$notContains = static function (string $haystack, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(!str_contains($haystack, $needle), $message . ': ' . $needle);
};

$controller = $read('src/Admin/Controller/EnrolmentDeskController.php');
$view = $read('src/Admin/View/EnrolmentDeskView.php');
$service = $read('src/Core/Application/EnrolmentDeskReadService.php');
$menu = $read('src/Admin/Controller/Menu.php');
$migrator = $read('src/Core/Infrastructure/Migration/Migrator.php');
$access = $read('src/Core/Application/StaffAccessService.php');

// 1. One surface, one capability, read-only.
$contains($controller, array(
    "public const PAGE = 'dzn-enrolment-desk';",
    "public const CAP  = 'dzn_use_enrolment_desk';",
    'current_user_can( self::CAP )',
    'wp_die(',
), 'The Desk must be a gated admin screen with its own capability');
$contains($controller, array(
    "public const ACTION = 'dzn_enrolment_desk';",
    "add_action( 'admin_post_' . self::ACTION",
    'check_admin_referer( self::ACTION )',
), 'The Desk must register exactly one nonce-checked command endpoint');
$notContains($service, array('$wpdb->insert', '$wpdb->update', '$wpdb->delete', '$wpdb->query'), 'The Desk read model must never write');
$contains($service, array(
    "'anchor' => '#dzn-record-outcome'",
    "'anchor' => '#dzn-execute-agreement'",
), 'The next action must deep-link to the exact existing control');
$contains($read('src/Admin/View/EnrolmentWorkspaceView.php'), array(
    'id="dzn-record-outcome"',
    'id="dzn-intro-complete"',
    'id="dzn-execute-agreement"',
), 'The existing panels must carry the ids the Desk links to');
$contains($service, array(
    "'anchor' => '&dzn_open=intro#dzn-create-intro'",
), 'Step 2 must open the existing Create intro dialog in one click');
$contains($read('src/Admin/View/EnrolmentWorkspaceView.php'), array(
    "=== 'intro'",
    '$openFromUrl',
), 'The workspace must open the Create intro dialog from a URL parameter');
$contains($view, array(
    "value=\"send_payment_link\"",
    "value=\"record_offline_payment\"",
    'admin-post.php',
), 'The Desk must post only its two supported commands');

// 2. Plain-language status, derived, with the payment gate stated.
$contains($service, array(
    "'label' => 'New request'",
    "'label' => 'Waiting for payment'",
    "'label' => 'Active term'",
    "'label' => 'Outcome due'",
    'self::status( (string) ( $case[\'stage_key\']',
), 'Status must be a derived plain-language vocabulary');
$contains($service, array(
    'No class exists before the payment is verified.',
), 'The Desk must state the payment gate on the Payment step');
$contains($view, array(
    'One person, one progression, one next action.',
), 'The Desk list must state its own contract, including that a converted intro and its term are one progression');
$contains($view, array(
    '<tbody class="dzn-desk-group">',
    'dzn-desk-group__count',
    '$row[\'desk_teacher\']',
    '$row[\'desk_when\']',
), 'The Desk must group rows by status and show the Teacher and the scheduled time');
$contains($service, array(
    "'desk_teacher'",
    "'desk_when'",
), 'Every desk row must carry the Teacher and the scheduled time');

// 3. Five steps, and every action points at the existing screen.
$contains($service, array(
    "'title'  => 'Contact & identity'",
    "'title'  => 'Teacher & schedule'",
    "'title'  => 'Price & plan'",
    "'title'  => 'Payment'",
    "'title'  => 'Term'",
), 'The detail must be five steps');
$contains($service, array(
    "admin_url( 'admin.php?page=dzn-enrolment-workspace&request_id='",
), 'Each next action must link to the existing case screen, not reimplement it');

// 4. Exceptions are single cards, not blocker counts.
$contains($service, array(
    '$this->alerts( $case )',
    'A queued message is not delivery.',
), 'Exceptions must be single actionable cards');

// 5. Capability installation and delegation.
$contains($menu, array(
    "['Enrolment desk', EnrolmentDeskController::CAP, EnrolmentDeskController::PAGE",
), 'The menu must expose the Desk under its capability');
$contains($migrator, array(
    "\$role->add_cap('dzn_use_enrolment_desk')",
    "\$deskRole->remove_cap('dzn_use_enrolment_desk')",
), 'The capability must be granted to administrators and refused to teacher/student roles');
$contains($access, array(
    "'dzn_use_enrolment_desk'",
), 'The delegated enrolment bundle must be able to carry the Desk capability');

// 6. Slice 2 commands: existing authorities, server-resolved identifiers, no direct writes.
$contains($controller, array(
    "public const ACTION = 'dzn_enrolment_desk';",
    "add_action( 'admin_post_' . self::ACTION",
    'check_admin_referer( self::ACTION )',
    "self::requireCap( 'dzn_manage_post_intro_automation' )",
    "self::requireCap( 'dzn_manage_payment_execution' )",
    '->continueAsAdministrator(',
    '->markStandardPaid(',
    '$read->paymentFacts( $requestId )',
), 'The Desk commands must be one nonce-checked endpoint using the existing authorities');
$notContains($controller, array(
    "\$_POST['offer_uid']",
    "\$_POST['preparation_uid']",
    "\$_POST['obligation_sequence']",
), 'Identifiers must never come from the request body');
$notContains($service, array('$wpdb->insert', '$wpdb->update', '$wpdb->delete'), 'The Desk read model must never write');
$contains($service, array(
    'function activeTerms(',
    "t.lifecycle_state='current'",
    "'Active term · '",
), 'The Desk list must include current terms, so enrolled people do not disappear from the one list');
$contains($service, array(
    'function confirmedIntros(',
    "c.state IN ('confirmed','awaiting_payment')",
    'new BookingJourneyReadService()',
), 'The Desk list must include confirmed and awaiting-payment introductions, with the journey status as the authority');
$contains($service, array(
    'function paymentFacts(',
    'commercial_offer_obligations',
    'commercial_obligation_settlements',
), 'Step 4 must read the real preparation, offer and obligation records');
$contains($view, array(
    "value=\"send_payment_link\"",
    "value=\"record_offline_payment\"",
), 'The Desk must post only its two supported commands');

// 7. Owner decision: coordination evidence is a timeline on the person page.
$contains($view, array(
    "(array) ( \$case['timeline'] ?? array() )",
    'Evidence',
), 'Coordination evidence must render as a timeline, not a case screen or drawer');

// 5. The Desk is fed the workspace stage keys, so every key bookingStage() can emit must map to an
//    approved plain-language label. String asserts on the table alone cannot see a key that is not
//    in it, which is how the raw "Teacher match" / "Post intro" labels shipped. See OPS-01/OPS-23.
$workspace = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
preg_match_all("/'key'\\s*=>\\s*'([a-z][a-z_]+)'/", $workspace, $keyMatches);
$stageKeys = array_values(array_unique($keyMatches[1]));
// The stage that depends on the clock names both of its keys inside a ternary.
$stageKeys = array_values(array_unique(array_merge($stageKeys, array('intro_scheduled', 'intro_outcome'))));
$assert(count($stageKeys) >= 12, 'The booking stage key scan found too few keys to be meaningful');
require_once $root . '/src/Core/Application/BookingJourneyReadService.php';
require_once $root . '/src/Core/Application/EnrolmentDeskReadService.php';
$approvedLabels = array(
    'Identity not verified', 'New request', 'Waiting for a Teacher', 'Intro booked',
    'Intro being prepared', 'Outcome due', 'Waiting for payment', 'Active term',
    'Declined', 'Closed', 'Needs review',
);
foreach ($stageKeys as $stageKey) {
    $status = \Delnavazan\Platform\Core\Application\EnrolmentDeskReadService::status($stageKey);
    $assert(
        in_array($status['label'], $approvedLabels, true),
        'Desk status for "' . $stageKey . '" must be plain language, got "' . $status['label'] . '"'
    );
    $assert(
        ! str_contains( $stageKey, '_' ) || $status['label'] !== ucfirst( str_replace( '_', ' ', $stageKey ) ),
        'Desk status for "' . $stageKey . '" must not echo the raw stage key'
    );
}
// A journey key must be accepted unchanged, so the list (which writes journey keys) and the detail
// page (which is fed workspace keys) render the same words.
$assert(
    \Delnavazan\Platform\Core\Application\EnrolmentDeskReadService::status('trial_scheduled') ===
    \Delnavazan\Platform\Core\Application\EnrolmentDeskReadService::status('intro_scheduled'),
    'A journey key and its workspace key must render the same Desk status'
);
// An unmapped stage is a projection defect, never a new request.
$assert(
    \Delnavazan\Platform\Core\Application\BookingJourneyReadService::statusForStage('not_a_stage')['key'] === 'needs_review',
    'An unknown stage must map to needs_review, not to new'
);

// 6. The Desk capability must be accepted by the read services the Desk calls and grantable by a role
//    template. Otherwise the page opens and the read path refuses it, and the coordinator role the
//    spec names cannot reach the surface at all. See OPS-03 / OPS-29.
$workspaceRead = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$assert(
    substr_count($workspaceRead, "'dzn_view_booking_requests', 'dzn_manage_booking_request_coordination', 'dzn_use_enrolment_desk'") >= 2,
    'The booking read paths the Desk calls must accept the Desk capability'
);
$journeyRead = $read('src/Core/Application/BookingJourneyReadService.php');
$assert(
    str_contains($journeyRead, "'dzn_manage_enrolments', 'dzn_use_enrolment_desk'"),
    'The journey status read must accept the Desk capability'
);
$permissionRegistry = $read('src/Core/Application/PermissionRegistry.php');
$assert(
    str_contains($permissionRegistry, "'desk' => self::action('Use the Enrolment desk'")
    && str_contains($permissionRegistry, "array('dzn_use_enrolment_desk')"),
    'A role template must be able to grant the Desk capability'
);
$accessRoles = $read('src/Core/Application/AccessRoleService.php');
$assert(
    str_contains($accessRoles, "'enrolment.trials.desk'"),
    'The academy coordinator template must include the Desk permission'
);
// The detail page must normalise the stage key exactly as the list does (OPS-02).
$contains($service, array(
    "BookingJourneyReadService::statusForStage( (string) ( \$case['stage_key'] ?? '' ) )",
), 'The Desk detail must normalise the stage key through the shared mapping');


// Owner decisions: a cancelled intro is not a dead end, and the Desk does not choose the payment
// plan. See OPS-10 / OPS-21.
$contains($view, array(
    "The Student chooses full payment or instalments in their account",
), 'The Desk must say the Student chooses the plan');
$contains($journeyRead, array(
    'Start a new request when the Student is ready to rebook',
), 'A cancelled introductory request must name the rebooking path');
$workspaceReadService = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$contains($workspaceReadService, array(
    "Start a new request when the Student is ready to rebook",
), 'The Enrolment queue must name the rebooking path for a cancelled intro');

// The payment step must not offer a control its handler will refuse, and must never invent a
// received date. See OPS-04 / OPS-05.
$contains($view, array(
    "current_user_can( 'dzn_manage_post_intro_automation' )",
), 'The send-payment-link form must be gated on the authority its handler needs');
$contains($controller, array(
    'manual_payment_received_on_required',
), 'A malformed received date must be refused by name');
$notContains($controller, array(
    '$receivedOn = gmdate(',
), 'The Desk must never substitute today for the received date');

// 8. One progression, not two records. A converted introduction keeps its confirmation row (the
//    state stays "confirmed" after the lesson) and also owns a live term, so the Desk listed the
//    same person twice: an intro row with no term facts and a term row with no intro. The journey
//    is one record, and the person page must show the term the intro produced.
$contains($service, array(
    'function onePerProgression(',
    'function progressionKey(',
    'self::onePerProgression( $rows )',
), 'The Desk list must collapse an introduction and the term it produced into one row');
$notContains($service, array(
    "\$case['enrolment_id']",
), 'The Term step must read the enrolment from the preparation, not from a key the case never sets');
$contains($service, array(
    "\$row['enrolment_id'] = (int) ( \$row['post_intro']['enrolment_id'] ?? 0 );",
    'function termFacts(',
    'function progression(',
), 'Every row and the person page must carry the enrolment the introduction converted into');

$deskClass = \Delnavazan\Platform\Core\Application\EnrolmentDeskReadService::class;
$introRow = array(
    'id' => 7, 'request_id' => 7, 'enrolment_id' => 55, 'student_id' => 9,
    'learner_name' => 'Synthetic Learner', 'reference' => 'BR-0007',
    'desk_status' => 'Active term', 'desk_next' => 'Open the enrolment', 'desk_tone' => 'ok',
    'desk_teacher' => '', 'desk_when' => 'Tue 18:45 Europe/Berlin',
    'sort_at' => '2026-11-24 10:00:00',
);
$termRow = array(
    'id' => 7, 'request_id' => 7, 'enrolment_id' => 55, 'student_id' => 9, 'is_term' => true,
    'learner_name' => 'Synthetic Learner', 'reference' => 'ENR-0055',
    'desk_status' => 'Active term · 7/12 · Teacher',
    'desk_next' => 'Open the enrolment', 'desk_tone' => 'ok',
    'desk_teacher' => 'Teacher', 'desk_when' => 'Tue 18:45 Europe/Berlin',
    'sort_at' => '2026-11-30 09:00:00',
    'term' => array( 'has_term' => true, 'enrolment_reference' => 'ENR-0055', 'progress' => '7/12' ),
);
$merged = $deskClass::onePerProgression( array( $introRow, $termRow ) );
$assert( count( $merged ) === 1, 'A converted introduction and its term must be one row, got ' . count( $merged ) );
$assert( (int) $merged[0]['id'] === 7, 'The one row must keep the request link so it opens the Desk person page' );
$assert( (string) $merged[0]['reference'] === 'ENR-0055', 'The one row must be identified by the enrolment it became' );
$assert( (string) $merged[0]['desk_origin'] === 'Intro BR-0007', 'The one row must name the introduction it came from' );
$assert( (string) $merged[0]['desk_status'] === 'Active term · 7/12 · Teacher', 'The live term must win the status' );
$assert( (string) $merged[0]['desk_next'] === 'Open the progression', 'The one row must open the whole progression' );
$assert( (string) $merged[0]['desk_teacher'] === 'Teacher', 'The one row must carry the live Teacher' );
$assert( (string) $merged[0]['sort_at'] === '2026-11-30 09:00:00', 'The one row must sort by its newest activity' );
$assert(
    (string) ( $merged[0]['progression']['term']['enrolment_reference'] ?? '' ) === 'ENR-0055'
    && (string) ( $merged[0]['progression']['intro']['reference'] ?? '' ) === 'BR-0007',
    'The one row must keep both halves of the progression for the person page'
);
// Two different enrolments for the same learner are two progressions, not one duplicate.
$assert(
    count( $deskClass::onePerProgression( array(
        array( 'id' => 0, 'request_id' => 0, 'enrolment_id' => 55, 'student_id' => 9, 'is_term' => true, 'desk_status' => 'Active term · 7/12' ),
        array( 'id' => 0, 'request_id' => 0, 'enrolment_id' => 56, 'student_id' => 9, 'is_term' => true, 'desk_status' => 'Active term · 1/12' ),
    ) ) ) === 2,
    'Two enrolments for one learner must stay two rows'
);
// A request that has not converted and an unrelated term are two progressions.
$assert(
    count( $deskClass::onePerProgression( array(
        array( 'id' => 7, 'request_id' => 7, 'enrolment_id' => 0, 'desk_status' => 'Outcome due' ),
        array( 'id' => 0, 'request_id' => 0, 'enrolment_id' => 55, 'student_id' => 9, 'is_term' => true, 'desk_status' => 'Active term · 7/12' ),
    ) ) ) === 2,
    'An unconverted request must not be merged into another enrolment'
);
// A row with no request or enrolment identity is never merged: we do not guess.
$assert(
    count( $deskClass::onePerProgression( array(
        array( 'id' => 0, 'learner_name' => 'A' ),
        array( 'id' => 0, 'learner_name' => 'B' ),
    ) ) ) === 2,
    'Rows without an identity must never be merged'
);

// 9. The public offer is judged, not just listed, on its own Settings → Courses tab. An
//    instrument row must carry how many Teachers the coverage atlas would offer it, how many
//    Students hold a current term on it, how much of the week is actually bookable, and how
//    often an intro on it became a term. Every number reuses the one existing definition: the
//    coverage clock for bookable slots and Teacher eligibility, activeTerms() for a live term,
//    conversionReport() for conversion. The Enrolment desk no longer renders or reads it.
$deskView = $read('src/Admin/View/EnrolmentDeskView.php');
$overview = $read('src/Admin/View/EnrolmentOverviewView.php');
$courseView = $read('src/Admin/View/CourseSettingsView.php');
$courseController = $read('src/Admin/Controller/CourseSettingsController.php');
$contains($service, array(
    'function instrumentStats(',
    'function share(',
    'InstrumentCoverageClockReadService',
    'booking_requests r',
    'post_intro_preparations pp',
    'r.privacy_erased_at IS NULL',
), 'Per-instrument facts must read the coverage clock and the canonical conversion join');
$contains($service, array(
    "t.lifecycle_state='current'",
), 'Active Students must mean a current term, the same definition the Desk list uses');
$contains($courseView, array(
    'function instruments(',
    'Public offer',
    'Offered instruments',
    'function offerStats(',
    'Active Teachers',
    'Active Students',
    'Bookable hours',
    'Intro → term',
    'dzn-offer-row__stats',
    'dzn_return_page',
), 'The Courses tab offer panel must show the four operator facts per instrument and return to Courses after an update');
$contains($courseController, array(
    "public const MENU_SLUG = 'dzn-courses';",
    "public const CAPABILITY = 'dzn_manage_courses';",
    'current_user_can(self::CAPABILITY)',
    '$read->instrumentStats()',
), 'The Courses tab must read instrument facts only for the operators who can see the offer panel');
$notContains($deskView, array(
    "\$panels['instruments']",
    'EnrolmentOverviewView::instruments(',
), 'The Enrolment desk must not render the offered instruments panel');
$notContains($controller, array('instrumentStats'), 'The Enrolment desk must not read the offered instruments panel facts');
$notContains($overview, array('function instruments(', 'function offerStats(', 'Offered instruments'), 'The Enrolment overview must not carry the offered instruments panel');
// A percentage is a fraction of a real denominator, rounded once, and never a guess.
$assert( $deskClass::share( 7, 12 ) === 58, 'Seven of twelve must read as 58 percent' );
$assert( $deskClass::share( 0, 0 ) === null, 'Nothing to divide by must read as no number, not zero percent' );
$assert( $deskClass::share( 0, 10 ) === 0, 'A real zero of ten must still read as zero percent' );
$assert( $deskClass::share( 5, 4 ) === 100, 'A share can never exceed one hundred percent' );

// 10. One class, findable anywhere on its timeline. The retired panel could only show the
//     closed records, so finding a class meant already knowing which half held it. The finder
//     replaces that split with a window — past, today, upcoming, a date range or any time —
//     and keeps the live queue above it untouched.
$contains($service, array(
    'function classFinder(',
    "\$this->workspace->classes( \$filters + array( 'per_page' => 25 ), false )",
), 'The Desk must find classes through the one class authority, never a second query');
$workspace = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$contains($workspace, array(
    'function classInSpan(',
    "'all', 'past', 'today', 'upcoming', 'range'",
    'function isoDate(',
), 'The class authority must own the timeline window');
$contains($overview, array(
    'function classFinder(',
    'Class finder',
    'name="class_q"',
    'name="class_span"',
    'name="class_from"',
    'name="class_to"',
    'name="class_order"',
    'Find classes',
    'Any time',
    'Date range',
), 'The class finder must offer a search, a window, a date range and an order');
$contains($controller, array(
    '$read->classFinder( $finder )',
    "current_user_can( 'dzn_manage_lessons' )",
    'function finderFilters(',
    'class_span',
    'class_from',
    'class_to',
    'class_page',
), 'The finder filters must be validated before the read, and only read for a class reader');
$contains($deskView, array(
    "\$panels['finder_filters'] ?? array()",
    'EnrolmentOverviewView::classFinder(',
), 'The Desk must render the finder from the filters it validated');
$notContains($deskView, array('history_q'), 'The retired history search must not survive beside the finder');

// The window is the only new decision the finder makes, so it is pinned directly: a class lands
// in exactly one window, and an Academy-local day is never decided by the server's own zone.
require_once $root . '/src/Core/Application/EnrolmentWorkspaceReadService.php';
$workspaceClass = \Delnavazan\Platform\Core\Application\EnrolmentWorkspaceReadService::class;
$inSpan = new \ReflectionMethod($workspaceClass, 'classInSpan');
$inSpan->setAccessible(true);
$spanReader = (new \ReflectionClass($workspaceClass))->newInstanceWithoutConstructor();
$laterToday = array('starts_at_utc' => '2026-12-01 15:00:00', 'local_date' => '2026-12-01', 'local_date_short' => '2026-12-01', 'bucket' => 'upcoming');
$now = '2026-12-01 12:00:00';
$assert($inSpan->invoke($spanReader, $laterToday, 'past', '', '', '2026-12-01', $now) === false, 'A class that starts later today is not in the past');
$assert($inSpan->invoke($spanReader, $laterToday, 'upcoming', '', '', '2026-12-01', $now) === true, 'A class that starts later today is upcoming');
$assert($inSpan->invoke($spanReader, $laterToday, 'today', '', '', '2026-12-01', $now) === true, 'A class on the Academy day is today');
$assert($inSpan->invoke($spanReader, $laterToday, 'today', '', '', '2026-12-02', $now) === false, 'Another Academy day is not today');
$assert($inSpan->invoke($spanReader, $laterToday, 'range', '2026-11-30', '2026-12-02', '2026-12-01', $now) === true, 'A class inside the range is found');
$assert($inSpan->invoke($spanReader, $laterToday, 'range', '2026-12-02', '', '2026-12-01', $now) === false, 'A class before the range start is not found');
$assert($inSpan->invoke($spanReader, $laterToday, 'range', '', '2026-11-30', '2026-12-01', $now) === false, 'A class after the range end is not found');
$assert($inSpan->invoke($spanReader, $laterToday, 'all', '', '', '2026-12-01', $now) === true, 'Any time keeps every class');
$assert($inSpan->invoke($spanReader, array('starts_at_utc' => '2026-12-05 15:00:00', 'local_date' => '2026-12-05', 'bucket' => 'history'), 'upcoming', '', '', '2026-12-01', $now) === false, 'A class already closed is never upcoming, even when its date is later');
$assert($inSpan->invoke($spanReader, array('starts_at_utc' => '', 'local_date' => ''), 'past', '', '', '2026-12-01', $now) === false, 'A class with no schedule is never in the past');

echo "Enrolment desk contract passed\n";
