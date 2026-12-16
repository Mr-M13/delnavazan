<?php
/**
 * Source contract for the retired Enrolment desk and the consolidated Enrolments surface.
 *
 * The separate Enrolment tab and its desk controller/view/overview were deleted. The shared
 * read projection and capability remain compatibility infrastructure (Courses reads the public
 * offer facts), and the Enrolments tab at dzn-academy owns the daily ledger and entry points.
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

// 1. The separate Enrolment desk screen and tab are gone, not merely unlinked.
foreach (array(
    'src/Admin/Controller/EnrolmentDeskController.php',
    'src/Admin/View/EnrolmentDeskView.php',
    'src/Admin/View/EnrolmentOverviewView.php',
) as $retired) {
    $assert(!is_file($root . '/' . $retired), 'The retired Enrolment desk file must be deleted: ' . $retired);
}
$shell = $read('src/Admin/Controller/AdminShellController.php');
$menu = $read('src/Admin/Controller/Menu.php');
$bootstrap = $read('delnavazan-platform.php');
$retiredScreen = $read('src/Admin/Controller/RetiredScreen.php');
$notContains($shell . $menu . $bootstrap . $retiredScreen, array(
    'dzn-enrolment-desk',
    'EnrolmentDeskController',
    'EnrolmentDeskView',
    'EnrolmentOverviewView',
    'dzn_enrolment_desk',
), 'No navigation, bootstrap or retired-route source may still reach the deleted Enrolment desk');
$notContains($menu, array("['Enrolment desk'"), 'The Enrolment desk menu entry must be gone');
$contains($shell, array(
    "'enrolments' => ['Enrolments'",
    "['Enrolments', 'dzn-academy', Menu::ENROLMENT_WORKSPACE_CAP]",
    "'dzn-academy' => 'enrolments'",
), 'The consolidated Enrolments tab must own the dzn-academy page');
$contains($bootstrap, array('AcademyTabController::register()'), 'The plugin bootstrap must still register the Enrolments controller');
$contains($menu, array("['Enrolments', self::ENROLMENT_WORKSPACE_CAP, 'dzn-academy'"), 'The Enrolments page must be registered with its capability and slug');
$contains($read('src/Admin/View/EnrolmentWorkspaceView.php'), array(
    'Open Enrolments',
    "admin_url('admin.php?page=dzn-academy')",
    'dzn-enrolment__pointer',
), 'The workspace pointer must open the consolidated Enrolments tab');

// 2. The shared read projection stays read-only and keeps its derived vocabulary.
$service = $read('src/Core/Application/EnrolmentDeskReadService.php');
$notContains($service, array('$wpdb->insert', '$wpdb->update', '$wpdb->delete', '$wpdb->query'), 'The shared read model must never write');
$contains($service, array(
    "'label' => 'New request'",
    "'label' => 'Waiting for payment'",
    "'label' => 'Active term'",
    "'label' => 'Outcome due'",
    'self::status( (string) ( $case[\'stage_key\']',
), 'Status must be a derived plain-language vocabulary');
$contains($service, array(
    "'anchor' => '#dzn-record-outcome'",
    "'anchor' => '#dzn-execute-agreement'",
    "'anchor' => '&dzn_open=intro#dzn-create-intro'",
), 'The derived next actions must keep their exact workspace anchors');
$contains($read('src/Admin/View/EnrolmentWorkspaceView.php'), array(
    'id="dzn-record-outcome"',
    'id="dzn-intro-complete"',
    'id="dzn-execute-agreement"',
    "=== 'intro'",
    '$openFromUrl',
), 'The existing workspace panels must carry the ids and Create-intro URL handoff the read model points to');

// 3. The capability remains compatible for existing roles and read services.
$migrator = $read('src/Core/Infrastructure/Migration/Migrator.php');
$access = $read('src/Core/Application/StaffAccessService.php');
$contains($migrator, array(
    "\$role->add_cap('dzn_use_enrolment_desk')",
    "\$deskRole->remove_cap('dzn_use_enrolment_desk')",
), 'The capability must remain granted to administrators and refused to teacher/student roles');
$contains($access, array("'dzn_use_enrolment_desk'"), 'The delegated enrolment bundle must remain able to carry the capability');
$permissionRegistry = $read('src/Core/Application/PermissionRegistry.php');
$assert(
    str_contains($permissionRegistry, "'desk' => self::action('Use the Enrolment desk'")
    && str_contains($permissionRegistry, "array('dzn_use_enrolment_desk')"),
    'A role template must remain able to grant the compatibility capability'
);
$accessRoles = $read('src/Core/Application/AccessRoleService.php');
$assert(str_contains($accessRoles, "'enrolment.trials.desk'"), 'The academy coordinator template must retain the compatibility permission');
$workspaceRead = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$assert(
    substr_count($workspaceRead, "'dzn_view_booking_requests', 'dzn_manage_booking_request_coordination', 'dzn_use_enrolment_desk'") >= 2,
    'The booking read paths must keep accepting the compatibility capability'
);
$journeyRead = $read('src/Core/Application/BookingJourneyReadService.php');
$assert(
    str_contains($journeyRead, "'dzn_manage_enrolments', 'dzn_use_enrolment_desk'"),
    'The journey status read must keep accepting the compatibility capability'
);
$contains($journeyRead, array('Start a new request when the Student is ready to rebook'), 'A cancelled introductory request must name the rebooking path');
$contains($workspaceRead, array('Start a new request when the Student is ready to rebook'), 'The Enrolment queue must name the rebooking path for a cancelled intro');

// 4. Pure status/normalisation behavior stays pinned.
$workspace = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
preg_match_all("/'key'\\s*=>\\s*'([a-z][a-z_]+)'/", $workspace, $keyMatches);
$stageKeys = array_values(array_unique($keyMatches[1]));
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
    $assert(in_array($status['label'], $approvedLabels, true), 'Status for "' . $stageKey . '" must be plain language, got "' . $status['label'] . '"');
    $assert(!str_contains($stageKey, '_') || $status['label'] !== ucfirst(str_replace('_', ' ', $stageKey)), 'Status for "' . $stageKey . '" must not echo the raw stage key');
}
$assert(
    \Delnavazan\Platform\Core\Application\EnrolmentDeskReadService::status('trial_scheduled') ===
    \Delnavazan\Platform\Core\Application\EnrolmentDeskReadService::status('intro_scheduled'),
    'A journey key and its workspace key must render the same status'
);
$assert(
    \Delnavazan\Platform\Core\Application\BookingJourneyReadService::statusForStage('not_a_stage')['key'] === 'needs_review',
    'An unknown stage must map to needs_review, not to new'
);

// 5. One progression, one row: a converted intro and its Term collapse.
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
    'term' => array('has_term' => true, 'enrolment_reference' => 'ENR-0055', 'progress' => '7/12'),
);
$merged = $deskClass::onePerProgression(array($introRow, $termRow));
$assert(count($merged) === 1, 'A converted introduction and its term must be one row, got ' . count($merged));
$assert((int) $merged[0]['id'] === 7, 'The one row must keep the request link');
$assert((string) $merged[0]['reference'] === 'ENR-0055', 'The one row must be identified by the enrolment it became');
$assert((string) $merged[0]['desk_origin'] === 'Intro BR-0007', 'The one row must name the introduction it came from');
$assert((string) $merged[0]['desk_status'] === 'Active term · 7/12 · Teacher', 'The live term must win the status');
$assert((string) $merged[0]['desk_next'] === 'Open the progression', 'The one row must open the whole progression');
$assert((string) $merged[0]['desk_teacher'] === 'Teacher', 'The one row must carry the live Teacher');
$assert((string) $merged[0]['sort_at'] === '2026-11-30 09:00:00', 'The one row must sort by its newest activity');
$assert(
    (string) ($merged[0]['progression']['term']['enrolment_reference'] ?? '') === 'ENR-0055'
    && (string) ($merged[0]['progression']['intro']['reference'] ?? '') === 'BR-0007',
    'The one row must keep both halves of the progression'
);
$assert(
    count($deskClass::onePerProgression(array(
        array('id' => 0, 'request_id' => 0, 'enrolment_id' => 55, 'student_id' => 9, 'is_term' => true, 'desk_status' => 'Active term · 7/12'),
        array('id' => 0, 'request_id' => 0, 'enrolment_id' => 56, 'student_id' => 9, 'is_term' => true, 'desk_status' => 'Active term · 1/12'),
    ))) === 2,
    'Two enrolments for one learner must stay two rows'
);
$assert(
    count($deskClass::onePerProgression(array(
        array('id' => 7, 'request_id' => 7, 'enrolment_id' => 0, 'desk_status' => 'Outcome due'),
        array('id' => 0, 'request_id' => 0, 'enrolment_id' => 55, 'student_id' => 9, 'is_term' => true, 'desk_status' => 'Active term · 7/12'),
    ))) === 2,
    'An unconverted request must not be merged into another enrolment'
);
$assert(
    count($deskClass::onePerProgression(array(
        array('id' => 0, 'learner_name' => 'A'),
        array('id' => 0, 'learner_name' => 'B'),
    ))) === 2,
    'Rows without an identity must never be merged'
);
$contains($service, array('function onePerProgression(', 'function progressionKey(', 'self::onePerProgression( $rows )', "\$row['enrolment_id'] = (int) ( \$row['post_intro']['enrolment_id'] ?? 0 );", 'function termFacts(', 'function progression('), 'Every row must carry the enrolment the introduction converted into');
$contains($service, array("BookingJourneyReadService::statusForStage( (string) ( \$case['stage_key'] ?? '' ) )"), 'Status must normalise the stage key through the shared mapping');

// 6. The public-offer facts remain owned by Settings → Courses, never re-added here.
$courseView = $read('src/Admin/View/CourseSettingsView.php');
$courseController = $read('src/Admin/Controller/CourseSettingsController.php');
$contains($service, array(
    'function instrumentStats(',
    'function share(',
    'InstrumentCoverageClockReadService',
    'booking_requests r',
    'post_intro_preparations pp',
    'r.privacy_erased_at IS NULL',
    "t.lifecycle_state='current'",
), 'Per-instrument facts must read the coverage clock and the canonical conversion join');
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
$assert($deskClass::share(7, 12) === 58, 'Seven of twelve must read as 58 percent');
$assert($deskClass::share(0, 0) === null, 'Nothing to divide by must read as no number, not zero percent');
$assert($deskClass::share(0, 10) === 0, 'A real zero of ten must still read as zero percent');
$assert($deskClass::share(5, 4) === 100, 'A share can never exceed one hundred percent');

// 7. The class finder delegates to the one class authority and keeps its window decisions.
$contains($service, array(
    'function classFinder(',
    "\$this->workspace->classes( \$filters + array( 'per_page' => 25 ), false )",
), 'The class finder must delegate through the one class authority, never a second query');
$contains($workspace, array(
    'function classInSpan(',
    "'all', 'past', 'today', 'upcoming', 'range'",
    'function isoDate(',
), 'The class authority must own the timeline window');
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

echo "Enrolment desk retirement contract passed\n";
