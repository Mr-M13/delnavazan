<?php
/**
 * Source and asset contract for the installable app shell.
 *
 * Proves the Platform serves the manifest and worker at root scope, the theme
 * emits and registers them, the icons are real PNGs at the declared sizes, and
 * every protected theme route stays network-only inside the worker.
 */

$root = dirname( __DIR__ );
$repo = dirname( $root );
$read = static function ( string $path ): string {
	$contents = @file_get_contents( $path );
	if ( ! is_string( $contents ) ) {
		throw new RuntimeException( 'Missing required file: ' . $path );
	}
	return $contents;
};
$expect = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$plugin = $read( $root . '/delnavazan-platform.php' );
$expect( false !== strpos( $plugin, 'Delnavazan\\Platform\\Pwa\\PwaShell::register();' ), 'The Plugin bootstrap must register the app shell exactly once.' );
$expect( 1 === substr_count( $plugin, 'PwaShell::register();' ), 'The app shell must have one registration point.' );

$functions = $read( $repo . '/theme/functions.php' );
$expect( false !== strpos( $functions, "'/inc/pwa.php'" ), 'The theme must load its app-shell presentation file.' );

$pwa = $read( $repo . '/theme/inc/pwa.php' );
$expect( false !== strpos( $pwa, 'rel="manifest"' ), 'The document head must publish the manifest.' );
$expect( false !== strpos( $pwa, 'rel="apple-touch-icon"' ), 'iOS installs need the Apple touch icon.' );
$expect( false !== strpos( $pwa, 'theme-color' ), 'The document head must publish the install theme colour.' );
$expect( false !== strpos( $pwa, "add_action( 'wp_head', 'dzn_theme_pwa_head', 2 );" ), 'The install tags must be emitted from wp_head.' );
$expect( false !== strpos( $pwa, 'function dzn_theme_pwa_seasonal_site_icon_meta_tags' ) && false !== strpos( $pwa, "add_filter( 'site_icon_meta_tags', 'dzn_theme_pwa_seasonal_site_icon_meta_tags' );" ), 'The seasonal mark must replace the saved WordPress Site Icon tags.' );
$expect( false !== strpos( $pwa, "assetUrl( 'apple-touch-icon.png' )" ) && false !== strpos( $pwa, "assetUrl( 'icon-512.png' )" ) && false !== strpos( $pwa, 'preg_replace' ), 'Every saved Site Icon tag must resolve through the seasonal app icons.' );
$expect( false !== strpos( $pwa, 'rel="icon"' ) && false !== strpos( $pwa, 'dzn_theme_seasonal_logo_active()' ), 'The document head must publish a seasonal favicon.' );
$expect( false !== strpos( $pwa, "'dznPwa'" ), 'The worker configuration must be localized to the theme script.' );
$expect( false !== strpos( $pwa, 'serviceWorkerUrl' ), 'The theme must register the Platform-served worker URL.' );
$expect( false !== strpos( $pwa, "'startUrl'" ) && false !== strpos( $pwa, '$shell::startUrl()' ), 'The theme must expose the dashboard entry URL to the app script.' );
$expect( false !== strpos( $pwa, 'PwaSettings' ) && false !== strpos( $pwa, 'themeColor()' ), 'The document head must use the administrator theme colour.' );
$expect( false !== strpos( $pwa, 'data-dzn-install-help' ) && false !== strpos( $pwa, "add_action( 'wp_footer', 'dzn_theme_pwa_install_help' );" ), 'The theme must render the install-help dialog in the footer.' );
$expect( false !== strpos( $pwa, 'function dzn_theme_pwa_install_banner' ) && false !== strpos( $pwa, 'data-dzn-install-surface' ) && false !== strpos( $pwa, 'data-dzn-install-dismiss' ), 'The theme must render a dismissible account install banner.' );
$expect( false !== strpos( $pwa, 'data-dzn-install-device="ios-safari"' ) && false !== strpos( $pwa, 'data-dzn-install-device="ios-chrome"' ) && false !== strpos( $pwa, 'data-dzn-install-device="ios-other"' ) && false !== strpos( $pwa, 'data-dzn-install-device="android"' ) && false !== strpos( $pwa, 'data-dzn-install-device="desktop"' ), 'The install help must expose browser-specific iOS instructions.' );
$expect( false !== strpos( $pwa, 'Add to Home Screen' ), 'Chrome on iOS must be told to use its own Add to Home Screen action.' );
$expect( false === strpos( $pwa, 'updateLabel' ), 'The theme must not localize the removed refresh banner.' );

$header = $read( $repo . '/theme/header.php' );
$expect( false === strpos( $header, 'data-dzn-install-app' ) && false === strpos( $header, 'site-header__install' ), 'The public header must not offer installation.' );

$studentShell = $read( $repo . '/theme/template-parts/portal/shell.php' );
$expect( false !== strpos( $studentShell, 'dzn_theme_pwa_install_banner()' ), 'The Student account must render the install banner.' );
$teacherShell = $read( $repo . '/theme/template-parts/teacher-portal/shell.php' );
$expect( false !== strpos( $teacherShell, 'dzn_theme_pwa_install_banner()' ), 'The Teacher account must render the install banner.' );

$script = $read( $repo . '/theme/assets/js/pwa.js' );
$expect( false !== strpos( $script, 'navigator.serviceWorker' ), 'The front end must register the worker.' );
$expect( false !== strpos( $script, 'beforeinstallprompt' ), 'The front end must capture the browser install prompt.' );
$expect( false !== strpos( $script, "addEventListener('appinstalled'" ), 'The front end must hide the install button after installation.' );
$expect( false !== strpos( $script, 'display-mode: standalone' ) && false !== strpos( $script, 'navigator.standalone' ), 'Installed app windows must not keep offering installation.' );
$expect( false !== strpos( $script, 'showModal' ) && false !== strpos( $script, 'data-dzn-install-help' ), 'Browsers without a prompt must open the reviewed help dialog.' );
$expect( false !== strpos( $script, '.register(config.serviceWorkerUrl' ), 'Registration must use the localized worker URL.' );
$expect( false !== strpos( $script, 'isAndroid' ) && false !== strpos( $script, 'iosInstallLabel' ), 'The install action must recognize Android and iOS and use the right label.' );
$expect( false !== strpos( $script, 'CriOS' ) && false !== strpos( $script, "'ios-chrome'" ) && false !== strpos( $script, "'ios-safari'" ), 'The install action must distinguish Chrome from Safari on iOS.' );
$expect( false !== strpos( $script, 'data-dzn-install-surface' ) && false !== strpos( $script, 'installDismissed' ) && false !== strpos( $script, 'dzn-pwa-install-dismissed' ), 'The account banner must be revealed once per device and honor a dismissal.' );
$expect( false !== strpos( $script, 'data-dzn-install-device' ), 'The help dialog must show the instructions for the current device.' );
$expect( false !== strpos( $script, 'promptEvent.prompt()' ) && false !== strpos( $script, 'userChoice' ), 'A supported browser must open its native install prompt on the tap.' );
$expect( false !== strpos( $script, 'config.startUrl' ) && false !== strpos( $script, 'window.location.replace' ) && false !== strpos( $script, 'isHomeLocation' ), 'An existing install that starts at the home page must move to the app entry.' );
$expect( false !== strpos( $script, 'defaultStandaloneSession' ) && false !== strpos( $script, 'input[name="rememberme"]' ) && false !== strpos( $script, '.checked = true' ), 'The installed app must default the sign-in to a persistent session.' );
$expect( false === strpos( $script, 'dzn-pwa-update' ) && false === strpos( $script, 'controllerchange' ), 'The refresh banner and its reload hand-off must stay removed.' );

$shell = $read( $root . '/src/Pwa/PwaShell.php' );
$expect( false !== strpos( $shell, "MANIFEST_PATH = '/manifest.webmanifest'" ), 'The manifest must be served at the install root.' );
$expect( false !== strpos( $shell, "SERVICE_WORKER_PATH = '/sw.js'" ), 'The worker must be served at the install root.' );
$expect( false !== strpos( $shell, "'?ver=' . rawurlencode(self::cacheVersion())" ), 'The worker URL must carry a release version so a CDN cannot pin an old worker.' );
$expect( false !== strpos( $shell, "'application/manifest+json; charset=utf-8'" ), 'The manifest must use its registered media type.' );
$expect( false !== strpos( $shell, "'text/javascript; charset=utf-8'" ), 'The worker must use a JavaScript media type.' );
$expect( false !== strpos( $shell, "'no-cache, max-age=0, must-revalidate'" ), 'Both shell resources must revalidate on every release.' );
$expect( false !== strpos( $shell, "'X-Content-Type-Options: nosniff'" ), 'The shell responses must not be sniffed.' );
$expect( false !== strpos( $shell, 'status_header( 200 );' ), 'The shell must replace the unresolved WordPress 404 with an explicit 200.' );
$expect( false !== strpos( $shell, "public static function startPath(): string" ) && false !== strpos( $shell, "'start_url' => self::startPath()" ), 'The installed app must open the dashboard entry, not the marketing home.' );
$expect( false !== strpos( $shell, "'id' => self::homePath()" ), 'Changing the start URL must not change the installed app identity.' );
$expect( false !== strpos( $shell, "'display' => 'standalone'" ), 'The manifest must declare a standalone display.' );
$expect( false !== strpos( $shell, "'lang' => 'fa-IR'" ), 'The manifest must declare the public language.' );
$expect( false !== strpos( $shell, "'dir' => 'rtl'" ), 'The manifest must declare the public direction.' );

/* The worker must exclude every protected route the theme owns. */
$routes = $read( $repo . '/theme/inc/routes.php' );
$expect( 1 === preg_match( '/\$protected\s*=\s*[^;]*?array\(\s*([^)]*)\)\s*,\s*(?:true|false)\s*\);/', $routes, $match ), 'The protected route list must stay discoverable for the worker contract.' );
preg_match_all( "/'([a-z0-9-]+)'/", $match[1], $slugs );
$expect( count( $slugs[1] ) >= 8, 'The protected route list must not shrink below the reviewed set.' );

$worker = $read( $root . '/assets/pwa/service-worker.js' );
foreach ( $slugs[1] as $slug ) {
	$expect( false !== strpos( $worker, "'/" . $slug . "/'" ), 'The worker must keep this protected route network-only: /' . $slug . '/' );
}
$expect( false !== strpos( $worker, 'function isPublicAsset' ), 'The worker must classify cacheable public assets explicitly.' );
$expect( false !== strpos( $worker, "'/wp-content/themes/'" ) && false !== strpos( $worker, "'/wp-content/plugins/'" ) && false !== strpos( $worker, "'/wp-includes/'" ), 'The worker must cache shipped theme, plugin and core assets.' );
$expect( false === strpos( $worker, "'/wp-content/uploads/'" ), 'The worker must never cache learner uploads.' );
$expect( false !== strpos( $worker, "cacheControl.indexOf('no-store')" ), 'The worker must never cache a no-store response.' );
$expect( false !== strpos( $worker, "request.method !== 'GET'" ), 'The worker must never intercept a write.' );
$expect( false !== strpos( $worker, "'/wp-json/'" ), 'REST responses must stay network-only.' );

$install = substr( $worker, (int) strpos( $worker, "addEventListener('install'" ), 180 );
$expect( false === strpos( $install, 'skipWaiting' ), 'A new worker must wait for the reviewed reload hand-off.' );

/* Icons are real PNGs at the sizes the manifest claims. */
$dimensions = static function ( string $file ): array {
	$bytes = (string) file_get_contents( $file );
	if ( substr( $bytes, 1, 3 ) !== 'PNG' ) {
		throw new RuntimeException( 'Not a PNG: ' . $file );
	}
	$size = unpack( 'Nwidth/Nheight', substr( $bytes, 16, 8 ) );
	return array( (int) $size['width'], (int) $size['height'] );
};
$expect( array( 192, 192 ) === $dimensions( $root . '/assets/pwa/icon-192.png' ), 'icon-192.png must be 192x192.' );
$expect( array( 512, 512 ) === $dimensions( $root . '/assets/pwa/icon-512.png' ), 'icon-512.png must be 512x512.' );
$expect( array( 512, 512 ) === $dimensions( $root . '/assets/pwa/icon-maskable-512.png' ), 'icon-maskable-512.png must be 512x512.' );
$expect( array( 180, 180 ) === $dimensions( $root . '/assets/pwa/apple-touch-icon.png' ), 'apple-touch-icon.png must be 180x180.' );
$expect( array( 600, 600 ) === $dimensions( $repo . '/theme/assets/images/delnavazan-logo-christmas.png' ), 'The public Christmas logo must be 600x600.' );

/* The seasonal set mirrors the everyday sizes and switches from one clock. */
$expect( array( 192, 192 ) === $dimensions( $root . '/assets/pwa/icon-192-christmas.png' ), 'icon-192-christmas.png must be 192x192.' );
$expect( array( 512, 512 ) === $dimensions( $root . '/assets/pwa/icon-512-christmas.png' ), 'icon-512-christmas.png must be 512x512.' );
$expect( array( 512, 512 ) === $dimensions( $root . '/assets/pwa/icon-maskable-512-christmas.png' ), 'icon-maskable-512-christmas.png must be 512x512.' );
$expect( array( 180, 180 ) === $dimensions( $root . '/assets/pwa/apple-touch-icon-christmas.png' ), 'apple-touch-icon-christmas.png must be 180x180.' );

$seasonal = $read( $root . '/src/Core/Support/SeasonalBranding.php' );
$expect( false !== strpos( $seasonal, '12 === $month' ) && false !== strpos( $seasonal, '1 === $month && 1 === $day' ), 'The Christmas window must be December through 1 January.' );
$expect( false !== strpos( $seasonal, 'wp_timezone' ) && false !== strpos( $seasonal, 'Australia/Sydney' ), 'The seasonal clock must follow the site timezone with the academy fallback.' );

$seasonalSettings = $read( $root . '/src/Pwa/PwaSettings.php' );
$expect( false !== strpos( $seasonalSettings, 'SEASONAL_ICON_FILES' ) && false !== strpos( $seasonalSettings, 'SeasonalBranding::isActive' ), 'The app icons must share the seasonal clock.' );
$expect( false !== strpos( $seasonalSettings, 'seasonalIconUrl' ) && false !== strpos( $seasonalSettings, 'filemtime' ), 'A seasonal icon must carry its own cache version.' );

$brand = $read( $repo . '/theme/inc/brand.php' );
$expect( false !== strpos( $brand, 'function dzn_theme_seasonal_logo_active' ) && false !== strpos( $brand, 'SeasonalBranding' ), 'The theme must read the shared seasonal clock.' );
$expect( false !== strpos( $brand, 'function dzn_theme_logo_uri' ) && false !== strpos( $brand, 'delnavazan-logo-christmas.png' ), 'The theme must resolve the Christmas logo through one helper.' );
$expect( false !== strpos( $header, 'has_custom_logo() && ! dzn_theme_seasonal_logo_active()' ) && false !== strpos( $header, 'dzn_theme_logo_uri()' ), 'The header must show the Christmas logo even when a custom logo is saved.' );
$expect( false !== strpos( $read( $repo . '/theme/footer.php' ), '$footer_logo_uri      = dzn_theme_logo_uri();' ), 'The footer must render the seasonal logo.' );
$expect( false !== strpos( $read( $repo . '/theme/template-parts/classroom/music.php' ), '$logo = dzn_theme_logo_uri();' ), 'The music classroom must render the seasonal logo.' );
$expect( false !== strpos( $read( $repo . '/theme/template-parts/classroom/meet.php' ), '$logo = dzn_theme_logo_uri();' ), 'The Meet classroom must render the seasonal logo.' );

/* The production package must ship the shell assets, not only their PHP route. */
$deploy = $read( $repo . '/deployment/production-deploy.sh' );
$expect( 1 === preg_match( '/readonly -a PLATFORM_PATHS=\((.*?)\)\s*readonly -a THEME_PATHS/s', $deploy, $platform_paths ), 'The production package path list must stay discoverable.' );
foreach ( array( 'platform/delnavazan-platform.php', 'platform/src', 'platform/content', 'platform/assets' ) as $path ) {
	$expect( false !== strpos( $platform_paths[1], $path ), 'The production package must include ' . $path . '.' );
}

/* Settings → App: one capability-gated, nonce-verified write path. */
$expect( 1 === substr_count( $plugin, 'PwaSettingsController::register();' ), 'The App settings controller must have one registration point.' );
$menu = $read( $root . '/src/Admin/Controller/Menu.php' );
$expect( false !== strpos( $menu, "['App', PwaSettingsController::CAPABILITY, PwaSettingsController::MENU_SLUG" ), 'The App page must be a Delnavazan settings destination.' );
$adminShell = $read( $root . '/src/Admin/Controller/AdminShellController.php' );
$expect( false !== strpos( $adminShell, "['App', 'dzn-app', 'manage_options']" ), 'The App page must appear in the Settings tab.' );
$expect( false !== strpos( $adminShell, "'app' => ['App', ['dzn-app']]" ), 'The App page must appear in the Settings navigation.' );
$expect( false !== strpos( $adminShell, "'dzn-app' => 'manage_options'" ), 'The App route must require the administrator capability.' );
$expect( false !== strpos( $adminShell, "'dzn-app' => 'settings'" ), 'The App route must stay inside Settings.' );

$controller = $read( $root . '/src/Admin/Controller/PwaSettingsController.php' );
$expect( false !== strpos( $controller, "MENU_SLUG = 'dzn-app'" ) && false !== strpos( $controller, "CAPABILITY = 'manage_options'" ), 'The App page must be administrator-only.' );
$expect( false !== strpos( $controller, 'check_admin_referer' ) && false !== strpos( $controller, 'wp_nonce_field' ), 'Every App write must be nonce-verified.' );
$expect( false !== strpos( $controller, 'media_handle_upload' ) && false !== strpos( $controller, 'PwaIconGenerator::generate' ), 'The App page must validate a logo through the Media Library and generate the icon set.' );
$expect( false !== strpos( $controller, 'wp_delete_attachment' ), 'A rejected logo upload must not leave an orphan attachment.' );
$expect( false !== strpos( $controller, "'dzn_pwa_logo'" ), 'The App form must expose the reviewed logo field.' );

$settingsClass = $read( $root . '/src/Pwa/PwaSettings.php' );
$expect( false !== strpos( $settingsClass, "OPTION = 'dzn_pwa_settings'" ), 'The App identity must have one storage option.' );
$expect( false !== strpos( $settingsClass, "ICON_DIRECTORY = 'dzn-pwa'" ) && false !== strpos( $settingsClass, 'wp_upload_dir' ), 'Generated icons must live in the managed uploads directory.' );
$expect( false !== strpos( $settingsClass, 'sanitizeColor' ) && false !== strpos( $settingsClass, '/^#[0-9a-fA-F]{6}$/' ), 'Colours must be constrained to six-digit hex.' );

$generator = $read( $root . '/src/Pwa/PwaIconGenerator.php' );
$expect( false !== strpos( $generator, "'icon-maskable-512.png' => array(512, 0.70)" ), 'The maskable icon must keep its safe padding.' );
$expect( false !== strpos( $generator, 'imagecopyresampled' ) && false !== strpos( $generator, 'imagepng' ), 'The generator must resize and write real PNGs.' );
$expect( false !== strpos( $generator, 'PwaSettings::ICON_FILES' ), 'Removal must be limited to the generated icon set.' );

$themeCss = $read( $repo . '/theme/assets/css/theme.css' );
$expect( false !== strpos( $themeCss, '.dzn-install-banner' ) && false !== strpos( $themeCss, '.dzn-pwa-install-help' ), 'The install banner and help dialog must have public styling.' );
$expect( false === strpos( $themeCss, '.site-header__install' ), 'The retired header install button must have no public styling.' );
$expect( false === strpos( $themeCss, '.dzn-pwa-update' ), 'The refresh banner must have no public styling.' );

echo "PWA shell contract passed\n";
