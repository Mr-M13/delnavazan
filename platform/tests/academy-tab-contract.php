<?php
/**
 * Source and unit contract for the Academy tab.
 *
 * The tab is a read-only ledger. This contract proves it is registered in the shared
 * shell, keeps the established eight primary areas, partitions every introduction
 * into exactly one section, and presents the requested columns without borrowing an
 * older screen's view.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$require = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$shell = $read('src/Admin/Controller/AdminShellController.php');
$menu = $read('src/Admin/Controller/Menu.php');
$bootstrap = $read('delnavazan-platform.php');
$controller = $read('src/Admin/Controller/AcademyTabController.php');
$service = $read('src/Core/Application/AcademyTabReadService.php');
$view = $read('src/Admin/View/AcademyTabView.php');
$css = $read('src/Admin/Assets/admin.css');

// The Academy tab is a destination inside Overview, never a ninth primary area.
$require(str_contains($shell, "['Academy', 'dzn-academy', Menu::ENROLMENT_WORKSPACE_CAP]"), 'Academy must be an Overview destination');
$require(str_contains($shell, "'dzn-academy' => 'overview'"), 'Academy must resolve to the Overview area');
$require(8 === preg_match_all("/\\n        '([a-z]+)' => \\['(?:Overview|Enrolment|Students|Teachers|Notifications|Finance|CRM|Settings)'/", $shell), 'Exactly eight primary areas must remain');
$require(str_contains($menu, "['Academy', self::ENROLMENT_WORKSPACE_CAP, 'dzn-academy'"), 'Academy must be a registered, capability-checked page');
$require(str_contains($bootstrap, 'AcademyTabController::register()'), 'The plugin bootstrap must register the Academy controller');
$require(str_contains($controller, "public const PAGE = 'dzn-academy'"), 'The canonical page slug must be dzn-academy');
$require(str_contains($controller, 'check_admin_referer'), 'Row actions must verify a nonce');
$require(str_contains($controller, 'wp_safe_redirect'), 'Row actions must redirect through a safe, server-built destination');
$require(str_contains($view, 'wp_nonce_field(AcademyTabController::ACTION'), 'The action form must carry the controller nonce');
$require(str_contains($view, 'AcademyClock::identifier()'), 'The Academy clock must be the single Academy timezone resolver');
$require(!str_contains($view, 'EnrolmentDeskView') && !str_contains($view, 'AcademyDashboardScreen'), 'The Academy tab must not reuse an older screen design');

// Read-only boundary.
$require(!preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i', $service), 'The Academy read service must not write');
$require(!str_contains($service, '->query('), 'The Academy read service must not issue raw write queries');
$require(str_contains($service, '$wpdb->prepare('), 'Identifiers and limits must be prepared');
$require(str_contains($service, 'privacy_erased_at IS NULL'), 'Privacy-erased introductions must never render');
$require(str_contains($service, 'canonical_continuation_cases'), 'Converted introductions must be detected from the continuation case');
$require(str_contains($service, 'platform_audit_events'), 'Historical import progress must be included in class progress');

// Presentation: the requested columns and the collapsed history.
foreach (array(
    '<th scope="col">Student</th>',
    '<th scope="col">Instrument</th>',
    '<th scope="col">Teacher</th>',
    '<th scope="col">Booked time</th>',
    '<th scope="col">Stage</th>',
    '<th scope="col">Next class</th>',
    '<th scope="col">Term</th>',
    '<th scope="col">Term no.</th>',
    '<th scope="col">Class</th>',
    '<th scope="col">Replacement</th>',
) as $column) {
    $require(str_contains($view, $column), 'Missing Academy column: ' . $column);
}
$require(str_contains($view, '<details class="dzn-academy-section dzn-academy-past">'), 'Past introductions must be collapsed');
$require(substr_count($view, '<details') === 1, 'Past introductions must be the only collapsed introduction section');
$require(str_contains($view, "array('Teacher'") && str_contains($view, "array('Student'") && str_contains($view, "array('Academy'"), 'Every time must render Teacher, Student and Academy clocks');
$require(str_contains($css, '.dzn-academy-table') && str_contains($css, '.dzn-academy-past'), 'Academy styles must be scoped to the new page');

require_once $root . '/src/Core/Application/AcademyTabReadService.php';
$classify = static fn(array $row): string => \Delnavazan\Platform\Core\Application\AcademyTabReadService::classify($row, '2026-12-08 12:00:00');
$base = array('converted' => false, 'intro_outcome' => '', 'preparation_state' => '', 'confirmation_state' => 'confirmed', 'starts_at_utc' => '2026-12-09 10:00:00', 'ends_at_utc' => '2026-12-09 11:00:00');
$cases = array(
    'converted' => array(array('converted' => true), 'converted'),
    'delivered waiting payment' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared'), 'completed'),
    'delivered payment received' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'payment_received'), 'completed'),
    'delivered without continuation' => array(array('intro_outcome' => 'delivered'), 'past'),
    'delivered expired continuation' => array(array('intro_outcome' => 'delivered', 'preparation_state' => 'expired'), 'past'),
    'student no show' => array(array('intro_outcome' => 'student_no_show'), 'past'),
    'teacher cancelled' => array(array('intro_outcome' => 'teacher_cancelled'), 'past'),
    'future confirmed' => array(array(), 'booked'),
    'future intro payment pending' => array(array('confirmation_state' => 'awaiting_payment'), 'booked'),
    'past confirmed awaiting outcome' => array(array('ends_at_utc' => '2026-12-08 10:00:00'), 'past'),
    'cancelled confirmation' => array(array('confirmation_state' => 'cancelled'), 'past'),
);
foreach ($cases as $label => [$override, $expected]) {
    $actual = $classify(array_merge($base, $override));
    $require($actual === $expected, 'Bucket for ' . $label . ' must be ' . $expected . ', got ' . $actual);
}

echo "Academy tab contract passed\n";
