<?php
/**
 * Source contract for the task-first Overview dashboard, Screen Options and the
 * grouped settings navigation. Presentation only; authority stays in services.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($expect): void {
    foreach ($needles as $needle) $expect(str_contains($source, $needle), $message . ': ' . $needle);
};

$dashboard = $read('src/Admin/Controller/AcademyOperationsController.php');
$readService = $read('src/Core/Application/AcademyDashboardReadService.php');
$screenOptions = $read('src/Admin/AcademyDashboardScreen.php');
$shell = $read('src/Admin/Controller/AdminShellController.php');
$screen = $read('src/Admin/Controller/ScreenController.php') . $read('src/Admin/View/TeacherWorkspaceView.php') . $read('src/Core/Application/TeacherWorkspaceReadService.php');
$menu = $read('src/Admin/Controller/Menu.php');
$routeSources = $menu;
foreach (glob($root . '/src/Admin/Controller/*.php') ?: array() as $controllerFile) {
    $routeSources .= (string) file_get_contents($controllerFile);
}
$bootstrap = $read('delnavazan-platform.php');
$css = $read('src/Admin/Assets/admin.css');

// The landing page is an attention inbox, not a raw record dump.
$contains($dashboard, array(
    'AcademyDashboardReadService',
    'AcademyDashboardScreen::shows(',
    'Needs Attention',
    'Coverage Clock',
    'pendingActions',
    'attentionAreas',
    'dzn-attention-group',
    "AcademyDashboardScreen::shows('coverage')",
    'AcademyCoverageController::renderAtlas',
), 'The Overview must expose only its attention inbox and the coverage clock.');
// The attention inbox opens with the Academy snapshot moved from the Academy tab: live
// introduction and term metrics drawn from the capability-gated snapshot read service.
$contains($dashboard, array(
    'snapshotBand',
    'Academy snapshot',
    'AcademySnapshotReadService',
    'dzn-snapshot-band',
    'dzn-academy-snapshot__card--intro',
    'dzn-academy-snapshot__card--terms',
    'dzn-kpi-grid',
    'dzn-kpi--restricted',
    'dzn-academy-metric__unavailable',
    'Unavailable',
    'dzn-academy-snapshot__health',
    'Active Intros',
    'Active Terms',
    'Scheduled Classes',
    'Conversion rate',
    "\$snapshot['intros']",
    "\$snapshot['terms']",
), 'The attention inbox must open with the Academy snapshot drawn from the snapshot read service.');
$contains($css, array('.dzn-snapshot-band', '.dzn-kpi-grid', '.dzn-kpi', '.dzn-kpi--restricted', '.dzn-academy-snapshot'), 'The Academy snapshot needs its KPI band styling.');
$expect(!str_contains($dashboard, 'wp_add_dashboard_widget'), 'The Overview must not register a WordPress dashboard widget.');
$overviewRender = substr($dashboard, strpos($dashboard, 'public static function screen()'), strpos($dashboard, 'private static function pendingActions') - strpos($dashboard, 'public static function screen()'));
foreach (array(
    'self::hero()', 'self::overviewCategories()', 'self::quickActions()', 'self::kpiCards(', 'self::pipelinePanel(',
    'self::activityPanel(', 'self::journeyQueue(', 'self::todayClasses()', 'self::scheduledIntroClasses()',
    'self::financePanel(', "shows('schedule')", "shows('finance')",
) as $removed) {
    $expect(!str_contains($overviewRender, $removed), 'Removed Overview section is still rendered: ' . $removed);
}
$expect(strpos($overviewRender, 'pendingActions(') < strpos($overviewRender, 'coveragePanel()'), 'Needs Attention must be the first Overview section and coverage follows it.');
$expect(!str_contains($dashboard, "'#'.(int)"), 'The dashboard must not show raw record identifiers as navigation labels.');
$expect(!str_contains($dashboard, 'INSERT INTO') && !str_contains($dashboard, 'UPDATE '), 'The dashboard controller must remain read-only.');
$contains($readService, array('public function summary(int $days = 30)'), 'The Overview activity window must be a real 30-day dataset.');

// Dashboard aggregates are capability-gated and never write.
$contains($readService, array(
    "current_user_can('dzn_manage_students')",
    "current_user_can('dzn_access_teacher_operations')",
    "current_user_can('dzn_manage_enrolments')",
    "current_user_can('dzn_view_booking_requests')",
    "current_user_can('dzn_manage_exceptions')",
    "current_user_can('dzn_manage_onboarding')",
    "current_user_can('dzn_manage_canonical_attendance_review')",
    "current_user_can('dzn_manage_lessons')",
    "current_user_can('dzn_view_finance_authority')",
    "FinanceAdminReadService",
    'pipeline',
    'trend',
), 'Dashboard aggregates must be individually capability-gated.');
$expect(!str_contains($readService, 'INSERT ') && !str_contains($readService, 'UPDATE ') && !str_contains($readService, 'DELETE '), 'Dashboard read service must never write.');

// Native Screen Options: section visibility is per-user and sanitised server-side.
$contains($screenOptions, array(
    "public const OPTION = 'dzn_academy_sections'",
    'public static function sections(): array',
    "'actions' => 'Needs Attention'",
    "'coverage' => 'Coverage Clock'",
    "add_action('current_screen'",
    "add_filter('screen_settings'",
    "add_filter('set_screen_option_' . self::OPTION",
    "add_filter('screen_options_show_submit'",
    'add_screen_option(self::OPTION',
    'wp_screen_options[value]',
    'get_user_meta(get_current_user_id(), self::OPTION, true)',
), 'Native Screen Options must expose the two retained sections.');
$expect(!str_contains($screenOptions, "'schedule' =>"), 'Screen Options must no longer offer a class-schedule section.');
$expect(!str_contains($screenOptions, "'finance' =>"), 'Screen Options must no longer offer a finance snapshot section.');
$contains($shell, array(
    'AcademyDashboardScreen::register()',
    "add_action('admin_enqueue_scripts', [__CLASS__, 'enqueueAssets'])",
    "add_filter('admin_body_class', [__CLASS__, 'bodyClass'])",
    'dzn-admin-page',
), 'The shell must register Screen Options and the shared admin design layer.');

// Settings stays one area with its work sections; every protected route remains registered.
$contains($shell, array(
    'SETTINGS_SECTIONS',
    "'general' => ['General'",
    "'app' => ['App'",
    "'courses' => ['Courses'",
    "'notifications' => ['Notifications'",
    "'integrations' => ['Integrations'",
    "'diagnostics' => ['Diagnostics'",
    "'godmode' => ['God Mode'",
    'renderSettingsNavigation',
), 'Settings must expose the agreed sections, with God Mode as a Settings section.');
$expect(!str_contains($shell, "'godmode' => ['God Mode', [\n            ['God Mode'"), 'God Mode must not be a primary navigation destination.');
$tabsStart = strpos($shell, 'private const TABS = [');
$tabsEnd = strpos($shell, 'The visible Settings navigation is exactly');
$tabsBlock = substr($shell, (int) $tabsStart, (int) $tabsEnd - (int) $tabsStart);
$expect(!str_contains($tabsBlock, "'godmode' =>"), 'God Mode must live in Settings, not in the primary navigation.');
$contains($shell, array("'dzn-god-mode' => 'settings'", "'dzn-god-mode' => 'dzn_access_god_mode'"), 'God Mode must resolve as a protected Settings section.');
foreach (array(
    "'dzn-general'", "'dzn-courses'", "'dzn-integration-email'", "'dzn-integration-whatsapp'", "'dzn-integration-sms'",
    "'dzn-communications'", "'dzn-communications-templates'", "'dzn-integrations'", "'dzn-integration-google'",
    "'dzn-staff-access'", "'dzn-system-health'", "'dzn-portal-capabilities'", "'dzn-core-dataset-readiness'",
) as $route) {
    $expect(str_contains($shell, $route), 'Grouped Settings lost a protected route: ' . $route);
    $expect(str_contains($routeSources, $route), 'Grouped Settings lost a registered WordPress route: ' . $route);
}

// Teacher finance is embedded rather than a placeholder for a future stage.
$contains($screen, array(
    'Rate timeline',
    'Statements',
    'Lesson payability',
    'statementReconciliation',
    'Record payment',
    'Record a new effective-dated rate',
    'Remaining outside this profile',
), 'Teacher records must embed the scoped finance read and command surfaces.');
$expect(!str_contains($screen, 'next implementation stage'), 'Teacher finance must not claim a future implementation stage.');

// Shared visual layer uses Delnavazan tokens and does not depend on the public theme CSS.
$contains($css, array(
    '--dzn-teal: #1e7b70',
    '--dzn-teal-deep: #104a4d',
    '--dzn-bg: #fbf8f2',
    '.dzn-admin-shell',
    '.dzn-attention',
    '.dzn-attention-stat',
    '.dzn-action-card',
    '.dzn-intro-response',
    '@media (max-width: 782px)',
), 'The admin design layer must carry Delnavazan brand tokens and responsive attention-inbox styles.');
$expect(!str_contains($css, '@import'), 'The admin stylesheet must not import the public theme stylesheet.');
$expect(str_contains($bootstrap, 'AdminShellController::register()'), 'The shell must remain registered by the plugin bootstrap.');

echo "Admin dashboard UX contract passed\n";
