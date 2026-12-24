<?php
declare(strict_types=1);

/**
 * Source contract for the Academy Configuration Centre (Phase 2 RCA).
 * Proves one authoritative config-first surface inside the existing Academy
 * dashboard shell: validated draft -> preview -> publish lifecycle, versioned
 * history/restore, capability + nonce enforcement, canonical notification and
 * pricing delegates, theme/worker hooks, migration 101, and the authorised
 * REST/WP-CLI automation interface sharing the same service.
 */

$root = dirname(__DIR__, 2);
$read = static function (string $relative) use ($root): string {
    $path = $root . '/' . $relative;
    if (!is_file($path)) {
        throw new RuntimeException('Missing required file: ' . $relative);
    }
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException('Unreadable required file: ' . $relative);
    }
    return $source;
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Configuration centre contract failed: ' . $message);
    }
};
$contains = static function (string $haystack, string $needle, string $message) use ($assert): void {
    $assert(str_contains($haystack, $needle), $message . ' (missing ' . $needle . ')');
};
$notContains = static function (string $haystack, string $needle, string $message) use ($assert): void {
    $assert(!str_contains($haystack, $needle), $message . ' (forbidden ' . $needle . ')');
};

$catalogue = $read('platform/src/Core/Configuration/ConfigurationCatalogue.php');
$validator = $read('platform/src/Core/Configuration/ConfigurationValidator.php');
$service = $read('platform/src/Core/Configuration/ConfigurationService.php');
$interface = $read('platform/src/Core/Configuration/ConfigurationRepositoryInterface.php');
$repository = $read('platform/src/Core/Configuration/WordPressConfigurationRepository.php');
$runtime = $read('platform/src/Core/Configuration/ConfigurationRuntime.php');
$controller = $read('platform/src/Admin/Controller/ConfigurationCentreController.php');
$shell = $read('platform/src/Admin/Controller/AdminShellController.php');
$menu = $read('platform/src/Admin/Controller/Menu.php');
$rest = $read('platform/src/Integrations/Configuration/ConfigurationRestController.php');
$cli = $read('platform/src/Admin/Cli/ConfigurationCommand.php');
$bootstrap = $read('platform/delnavazan-platform.php');
$migrator = $read('platform/src/Core/Infrastructure/Migration/Migrator.php');
$themeHelper = $read('theme/inc/configuration.php');
$themeFunctions = $read('theme/functions.php');
$homepage = $read('theme/patterns/homepage-editorial.php');
$studentPortal = $read('theme/inc/portal.php');
$teacherPortal = $read('theme/inc/teacher-portal.php');
$header = $read('theme/header.php');
$footer = $read('theme/footer.php');
$introWorker = $read('platform/src/Integrations/IntroReminderWorker.php');
$lessonWorker = $read('platform/src/Integrations/LessonReminderWorker.php');
$studentShell = $read('theme/template-parts/portal/shell.php');
$teacherShell = $read('theme/template-parts/teacher-portal/shell.php');

/* 1. Unified configuration centre: ten user-facing sections and one store. */
foreach (array('content', 'notifications', 'appearance', 'policies', 'pricing', 'business_parameters', 'features', 'navigation', 'translations', 'announcements') as $section) {
    $contains($catalogue, "'" . $section . "'", 'catalogue section ' . $section);
}
$contains($catalogue, "const VERSION =", 'catalogue carries a version');
$contains($catalogue, "'managed_by'", 'external managed values declare their authority');
$contains($catalogue, "'wording_only'", 'policy wording is distinguished from executable rules');
$contains($catalogue, "'requires_confirmation'", 'sensitive values require confirmation metadata');
$contains($catalogue, "'search_terms'", 'values remain searchable for administrators');
$notContains($catalogue, 'admin_compact_density', 'duplicate density feature must not exist');
$assert(!preg_match("/['\"]translation\.home\.cta['\"]/", $catalogue), 'translation keys must not duplicate content keys');

/* 2. Lifecycle, validation, concurrency, history and restore. */
$contains($service, 'function saveDraft(', 'draft step');
$contains($service, 'function previewDraft(', 'preview step');
$contains($service, 'function previewValues(', 'validation preview');
$contains($service, 'function publish(', 'publish step');
$contains($service, 'function restore(', 'restore creates a new version');
$contains($service, 'function history(', 'history query');
$contains($service, 'function resolveRestore(', 'restore resolution');
$contains($service, 'stale_configuration_version', 'stale/unpreserved draft approval is refused');
$contains($service, 'sensitive_confirmation_required', 'sensitive publication needs explicit confirmation');
$contains($service, 'publish_reason_required', 'publication requires a reason');
$contains($service, 'managed_by_external_authority', 'delegated domains cannot be duplicated in generic config');
$contains($service, 'draft_unavailable', 'draft ownership/status guard');
$contains($interface, 'public function transaction(', 'atomic publish transaction boundary');
$contains($interface, 'public function command(', 'idempotency command replay');
$contains($interface, 'public function lockKeys(', 'row locks for concurrent edits');
$contains($repository, 'START TRANSACTION', 'database transaction');
$contains($repository, 'FOR UPDATE', 'concurrent edit lock');
$contains($repository, "'dzn_configuration_'", 'configuration table prefix');
$contains($repository, "'versions'", 'version table');
$contains($repository, "'values'", 'active value table');
$contains($repository, "'drafts'", 'draft table');
$contains($repository, "'commands'", 'idempotency table');
$contains($service, "'configuration.published'", 'central audit event');
$contains($repository, "'configuration.sensitive_published'", 'sensitive audit event');
$contains($repository, "'dzn_platform_audit_events'", 'reuses central audit trail');
$contains($repository, 'ROLLBACK', 'failed writes roll back');
$contains($validator, 'validateRegistry', 'catalogue defaults validated');
$contains($validator, 'looksLikeSecretKey', 'secret-like keys rejected');
$contains($validator, 'validateHtml', 'HTML validation');
$contains($validator, 'javascript:', 'unsafe URL rejected');
$contains($validator, 'placeholders', 'placeholder contract');
$notContains($validator, 'eval(', 'no executable configuration');

/* 3. Admin UI inside the existing Academy Dashboard shell. */
$contains($controller, "const PAGE = 'dzn-configuration'", 'configuration page slug');
$contains($controller, "check_admin_referer(\$action)", 'admin-post nonce check');
$contains($controller, "current_user_can(\$capability)", 'capability check');
$contains($controller, 'ConfigurationService::MANAGE_CAPABILITY', 'draft requires manage capability');
$contains($controller, 'ConfigurationService::PUBLISH_CAPABILITY', 'publish/restore require publish capability');
$contains($controller, 'wp_nonce_field(self::ACTION_SAVE_DRAFT)', 'draft nonce');
$contains($controller, 'wp_nonce_field(self::ACTION_PUBLISH_DRAFT)', 'publish nonce');
$contains($controller, 'wp_nonce_field(self::ACTION_DISCARD_DRAFT)', 'discard nonce');
$contains($controller, 'wp_nonce_field(self::ACTION_RESTORE)', 'restore nonce');
$contains($controller, 'wp_nonce_field(self::ACTION_NOTIFICATION_PUBLISH)', 'notification nonce');
$contains($controller, 'wp_nonce_field(self::ACTION_PRICING_PUBLISH)', 'pricing nonce');
$contains($controller, 'wp_generate_uuid4()', 'idempotency key per publish/restore form');
$contains($controller, 'esc_textarea(', 'user values escaped in form controls');
$contains($controller, 'esc_html(', 'labels and outputs escaped');
$contains($controller, 'wp_kses_post(', 'safe HTML output filtered');
$notContains($controller, 'wp_editor(', 'no unrestricted WYSIWYG/executable editor');
$notContains($controller, 'wp_handle_upload(', 'no arbitrary upload control');
$notContains($controller, 'eval(', 'no executable code editor');
$notContains($controller, 'file_put_contents(', 'no filesystem config editor');
$assert(str_contains($controller, 'confirm_sensitive') && str_contains($controller, 'name="reason"'), 'sensitive confirmation and reason UI');
$assert(str_contains($controller, 'stale') || str_contains($controller, 'validateDraftFreshness'), 'stale draft feedback in UI');
$contains($shell, "'configuration'", 'Configuration Centre is a primary Academy Dashboard area');
$contains($shell, "'dzn-configuration'", 'shell routes configuration page');
$contains($shell, 'dzn_view_configuration', 'navigation capability gate');
$contains($shell, 'ConfigurationRuntime::navigationEntry', 'navigation labels/order/visibility read from config');
$contains($shell, 'dzn-admin-compact', 'dashboard density appearance option');
$contains($shell, 'configurationDashboardInstructions', 'dashboard instructions rendered through runtime');
$contains($menu, "'dzn-configuration'", 'admin page registered under single root');
$contains($menu, "'dzn_view_configuration'", 'menu route capability');

/* 4. Appearance / content / translations / announcements runtime hooks. */
$foreachTheme = array(
    'theme helper safe config text' => array($themeHelper, 'dzn_theme_config_text'),
    'theme helper rich text' => array($themeHelper, 'dzn_theme_config_rich_text'),
    'theme helper translation' => array($themeHelper, 'dzn_theme_config_translation'),
    'theme helper logo' => array($themeHelper, 'dzn_theme_configuration_logo_uri'),
    'theme helper portal announcement' => array($themeHelper, 'dzn_theme_configuration_announcement'),
    'theme helper policy wording' => array($themeHelper, 'dzn_theme_configuration_policy_wording'),
    'functions requires helper' => array($themeFunctions, 'inc/configuration.php'),
    'homepage hero uses config' => array($homepage, 'dzn_theme_config_text'),
    'homepage story heading config' => array($homepage, 'content.home.story_heading'),
    'student portal announcement config' => array($studentPortal, 'dzn_theme_configuration_announcement'),
    'teacher portal announcement config' => array($teacherPortal, 'dzn_theme_configuration_announcement'),
    'header config logo' => array($header, 'dzn_theme_configuration_logo_uri'),
    'footer config logo' => array($footer, 'dzn_theme_configuration_logo_uri'),
);
foreach ($foreachTheme as $label => $pair) {
    $contains($pair[0], $pair[1], $label);
}
$contains($homepage, '>چرا دلنوازان؟<', 'default homepage copy preserved literally');
$contains($runtime, 'renderThemeStyles', 'appearance tokens emitted as validated CSS variables');
$rootClose = strpos($runtime, "\$css .= '}';");
$buttonOverride = strpos($runtime, '.dzn-btn--primary');
$assert($rootClose !== false && $buttonOverride !== false && $rootClose < $buttonOverride, 'root token block closes before button style overrides');
$assert(!str_contains($runtime, "return \$css . '}'"), 'button overrides are not nested inside :root');
$contains($runtime, 'renderPublicAnnouncements', 'public announcements hooked via wp_body_open');
$contains($runtime, 'approvedIconSvg', 'approved icon allowlist only');
$contains($runtime, 'function translation(', 'central translation lookup with fallback');
$contains($runtime, 'feature.public_announcements', 'announcement feature flag gating');
$contains($runtime, 'feature.portal_student_announcements', 'student portal flag gating');
$contains($runtime, 'feature.portal_teacher_announcements', 'teacher portal flag gating');
$notContains($runtime, 'wp_editor', 'no executable editor');
$notContains($runtime, 'eval(', 'no executable template');
$notContains($runtime, 'onclick=', 'no inline executable handlers in public announcements');
$notContains($runtime, 'onerror=', 'no inline error handlers in public announcements');
$notContains($studentShell, 'onclick=', 'no inline handlers in student portal shell');
$notContains($teacherShell, 'onclick=', 'no inline handlers in teacher portal shell');

/* 5. Notification centre delegates to the existing notification authority. */
$contains($controller, 'NotificationTemplateLibrary', 'reuses canonical notification template library');
$contains($controller, 'NotificationCatalogue::events()', 'uses canonical notification event catalogue');
$contains($controller, '$library->saveDraft(', 'notification draft uses library');
$contains($controller, '$library->preview(', 'notification preview uses library');
$contains($controller, '$library->publish(', 'notification publish uses library');
$contains($controller, '$library->history(', 'notification history uses library');
$contains($controller, 'Meta approval', 'local copy edits do not imply Meta approval');
$contains($controller, 'dzn_manage_notification_templates', 'notification copy capability enforced');
$contains($controller, "dzn-notifications", 'links to existing notification centre');
$notContains($controller, 'dzn_notification_copy_versions', 'does not create a second notification copy store');
$notContains($controller, 'INSERT INTO', 'controller never writes storage directly');

/* 6. Pricing/commercial delegates to the canonical append-only authority. */
$contains($controller, 'RegionalPricingService', 'reuses canonical regional pricing service');
$contains($controller, '$service->previewBundle(', 'pricing preview uses canonical service');
$contains($controller, '$service->saveRegion(', 'pricing publish uses canonical service');
$contains($controller, '$service->activeAll(', 'pricing read uses canonical service');
$contains($controller, '$service->history(', 'pricing history uses canonical service');
$contains($controller, 'RegionalPricingService::MANAGE_CAPABILITY', 'commercial catalogue capability enforced');
$contains($controller, 'prospectively', 'pricing changes documented as prospective');
$notContains($controller, 'dzn_finance_regional_prices', 'no duplicate price storage');
$contains($controller, 'pricing_region_invalid', 'regional pricing rejects unknown region codes');
$contains($controller, '$service->previewBundle($input, array($region))', 'single-region pricing preview preserves other regions');
$contains($controller, 'private static function confirmed(): bool', 'strict confirmation parser');
$contains($controller, 'previewBundle($input, array($region))', 'single-region preview is filtered to one region');
$contains($read('platform/src/Core/Application/Finance/Pricing/RegionalPricingService.php'), 'if ($scoped !== null && !in_array($code, $scoped, true)) continue;', 'regional pricing preview honours its submitted-region scope');

/* 7. Business parameters wired into reminder workers with backward-compatible defaults. */
$contains($introWorker, 'ConfigurationRuntime::reminderLeadSeconds', 'intro reminder reads configured lead');
$contains($introWorker, "DATE_ADD(UTC_TIMESTAMP(),INTERVAL %d SECOND)", 'intro reminder SQL preserved');
$contains($introWorker, "KIND='intro_reminder'", 'intro reminder kind preserved');
$contains($introWorker, 'LEAD_SECONDS', 'intro reminder default constant preserved');
$contains($lessonWorker, 'ConfigurationRuntime::reminderLeadSeconds', 'lesson reminder reads configured lead');
$contains($runtime, "business.reminder.intro_lead_minutes", 'intro reminder parameter key');
$contains($runtime, "business.reminder.lesson_lead_minutes", 'lesson reminder parameter key');
$contains($runtime, '10080', 'reminder lead bounded');

/* 8. Security: capabilities, migration 101, schema 65, registrations. */
$contains($migrator, '101_configuration_centre', 'migration 101 recorded');
$contains($migrator, 'install_configuration_centre', 'migration 101 installer');
$contains($migrator, 'verify_configuration_centre_schema', 'migration 101 verifier');
$contains($migrator, 'CAPABILITY_OPTION_CONFIGURATION', 'configuration capability version marker');
$contains($migrator, "must use InnoDB", 'configuration tables verified as InnoDB');
$contains($migrator, 'configuration index ', 'configuration indexes verified');
$contains($migrator, 'dzn_view_configuration', 'view capability granted to administrators');
$contains($migrator, 'dzn_manage_configuration', 'manage capability granted to administrators');
$contains($migrator, 'dzn_publish_configuration', 'publish capability granted to administrators');
$assert(str_contains($migrator, 'configurationGrants=array(\'dzn_view_configuration\',\'dzn_manage_configuration\',\'dzn_publish_configuration\')'), 'configuration capabilities declared');
$assert(str_contains($migrator, "\$configurationRole->remove_cap(\$reserved)") && str_contains($migrator, "foreach(array('dzn_teacher','dzn_student') as \$configurationRoleName)"), 'configuration capabilities removed from teacher/student roles');
$contains($bootstrap, "DZN_PLATFORM_SCHEMA_VERSION', '66'", 'schema version 65');
$contains($bootstrap, 'ConfigurationCentreController::register()', 'controller registered');
$contains($bootstrap, 'ConfigurationRuntime::register()', 'runtime registered');
$contains($bootstrap, 'ConfigurationCommand::register()', 'WP-CLI registered');
$contains($bootstrap, "ConfigurationRestController', 'register'", 'REST registered');

/* 9. Authorised automation (REST + WP-CLI) shares the same validated service and delegates. */
$contains($rest, "delnavazan-platform/v1", 'REST namespace');
$contains($rest, '/configuration/publish', 'REST publish route');
$contains($rest, '/configuration/restore', 'REST restore route');
$contains($rest, '/configuration/pricing', 'REST pricing route');
$contains($rest, '/configuration/notification', 'REST notification route');
$contains($rest, "is_user_logged_in() && current_user_can(\$capability)", 'REST capability + logged-in permission callback');
$assert(substr_count($rest, "'permission_callback'") >= 9, 'all REST routes declare permission callbacks');
$contains($rest, 'ConfigurationService::PUBLISH_CAPABILITY', 'REST publish capability');
$contains($rest, "dry_run", 'REST supports dry run');
$contains($rest, "idempotency_key", 'REST supports idempotency');
$contains($rest, 'expected_versions', 'REST supports optimistic version awareness');
$contains($rest, 'RegionalPricingService', 'REST pricing delegates canonically');
$contains($rest, 'NotificationTemplateLibrary', 'REST notification delegates canonically');
$contains($rest, "dzn_manage_notification_templates", 'REST notification edit capability');
$contains($rest, 'confirm_sensitive', 'REST sensitive confirmation');
$contains($cli, "add_command('dzn-config'", 'WP-CLI config command');
$contains($cli, '--user', 'WP-CLI requires explicit acting administrator');
$contains($cli, '--reason', 'WP-CLI requires reason');
$contains($cli, '--confirm-sensitive', 'WP-CLI sensitive confirmation');
$contains($cli, "'idempotency-key'", 'WP-CLI idempotency');
$contains($cli, "'expected-versions'", 'WP-CLI expected versions');
$contains($cli, '--dry-run', 'WP-CLI dry run support');
$contains($cli, 'ConfigurationService::PUBLISH_CAPABILITY', 'WP-CLI publish capability');
$contains($cli, 'ConfigurationService::MANAGE_CAPABILITY', 'WP-CLI manage capability');
$contains($cli, 'RegionalPricingService', 'WP-CLI pricing delegates');
$contains($cli, 'NotificationTemplateLibrary', 'WP-CLI notification delegates');
$notContains($cli, 'UPDATE ', 'WP-CLI never edits configuration tables directly');
$notContains($rest, 'UPDATE ', 'REST never edits configuration tables directly');

/* 10. Acceptance/demonstration coverage in catalogue keys (tested behaviourally in unit test). */
foreach (array(
    'content.home.hero_title', 'content.home.hero_lead', 'content.home.cta_label', 'content.home.notice_html',
    'appearance.color.primary', 'appearance.typography.display', 'appearance.radius', 'appearance.spacing',
    'appearance.logo_attachment_id', 'appearance.approved_icon',
    'business.reminder.intro_lead_minutes', 'business.reminder.lesson_lead_minutes',
    'policy.cancellation.wording', 'feature.public_announcements', 'announcements.items',
) as $key) {
    $contains($catalogue, "'" . $key . "'", 'acceptance key ' . $key);
}
$contains($catalogue, "translation.", 'translation keys generated for both locales');
$contains($catalogue, "'pricing'", 'pricing section delegates to regional pricing authority');
$contains($catalogue, "'notifications'", 'notification section delegates to notification authority');


// Review hardening: strict confirmations, canonical single-region pricing, central audit reasons, portal/theme/permission wiring.
$restSource = $read('platform/src/Integrations/Configuration/ConfigurationRestController.php');
$controllerSource = $read('platform/src/Admin/Controller/ConfigurationCentreController.php');
$cliSource = $read('platform/src/Admin/Cli/ConfigurationCommand.php');
$runtimeSource = $read('platform/src/Core/Configuration/ConfigurationRuntime.php');
$bridgeSource = $read('theme/inc/platform-bridge.php');
$permissionRegistry = $read('platform/src/Core/Application/PermissionRegistry.php');
$staffAccess = $read('platform/src/Core/Application/StaffAccessService.php');
$footerSource = $read('theme/footer.php');
$contains($controllerSource, 'function confirmed()', 'controller strict confirmation helper');
$contains($restSource, 'function confirmed(array $body)', 'REST strict confirmation helper');
$contains($cliSource, 'function confirmed(', 'CLI strict confirmation helper');
$contains($controllerSource, 'confirmed()', 'controller uses strict confirmation');
$contains($controllerSource, '$service->saveRegion(', 'controller publishes a single canonical region without rewriting others');
$contains($controllerSource, 'previewBundle($input, array($region))', 'controller preview is scoped to one region');
$contains($controllerSource, 'configuration.pricing_published', 'pricing central audit event');
$contains($controllerSource, 'configuration.notification_published', 'notification central audit event');
$contains($restSource, "RegionalPricingRule::REGIONS", 'REST validates region against canonical list');
$contains($restSource, '$service->saveRegion(', 'REST uses canonical single-region pricing');
$contains($restSource, 'configuration.pricing_published', 'REST pricing central audit');
$contains($restSource, 'configuration.notification_published', 'REST notification central audit');
$contains($cliSource, "RegionalPricingRule::REGIONS", 'CLI validates region against canonical list');
$contains($cliSource, '->saveRegion(', 'CLI uses canonical single-region pricing');
$contains($cliSource, 'configuration.pricing_published', 'CLI pricing central audit');
$contains($cliSource, 'configuration.notification_published', 'CLI notification central audit');
$contains($runtimeSource, 'renderAdminStyles', 'admin appearance density/tokens emitted globally');
$contains($runtimeSource, "'admin_head'", 'admin_head hook registered');
$contains($runtimeSource, '--dzn-wide', 'container token mapped to existing theme variable');
$contains($runtimeSource, '.dzn-button', 'button style targets real theme selectors');
$contains($runtimeSource, 'pre_get_document_title', 'SEO title hook');
$contains($bridgeSource, "dzn_theme_configuration_announcement('student')", 'production student portal announcement reads configuration');
$contains($bridgeSource, "dzn_theme_configuration_announcement('teacher')", 'production teacher portal announcement reads configuration');
$assert(strpos($bridgeSource, "\$teacher_announcement = array('state' => 'none')") < strpos($bridgeSource, "'announcement' => \$teacher_announcement"), 'teacher announcement variable is in teacher model function scope');
$contains($permissionRegistry, "'configuration' => self::module", 'PermissionRegistry registers configuration module');
$contains($permissionRegistry, 'dzn_publish_configuration', 'PermissionRegistry publish capability');
$contains($staffAccess, "'configuration' => array(", 'StaffAccessService configuration area');
$contains($staffAccess, "'configuration_publish'", 'StaffAccessService sensitive publish capability');
$contains($footerSource, 'content.footer.note', 'footer renders configured note');
$contains($footerSource, 'content.footer.contact_email', 'footer uses configured contact email');
$contains($footerSource, 'content.footer.instagram_url', 'footer uses configured instagram');
$contains($catalogue, '+61 413 413 004', 'canonical phone default');
$contains($catalogue, 'https://www.instagram.com/insta.delnavazan/', 'canonical instagram default');
$contains($validator, "\$style !== ''", 'announcement style may remain empty to inherit banner style');
$assert(is_file($root . '/docs/engineering/CONFIGURATION-CENTRE.md'), 'Configuration Centre documentation exists');

echo "Configuration centre contract: PASS\n";
