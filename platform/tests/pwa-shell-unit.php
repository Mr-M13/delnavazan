<?php
/**
 * The installable app shell: manifest shape, cache versioning and worker text.
 *
 * Runs without WordPress. WP entry points are stubbed so the Platform class can
 * be exercised as the pure surface it is.
 */

define( 'DZN_PLATFORM_VERSION', '0.1.0' );
define( 'DZN_PLATFORM_BUILD_ID', 'test-build' );
define( 'DZN_PLATFORM_FILE', dirname( __DIR__ ) . '/delnavazan-platform.php' );
define( 'DZN_PLATFORM_DIR', dirname( __DIR__ ) . '/' );

$GLOBALS['dzn_test_home_url'] = 'https://delnavazan.com';
$GLOBALS['dzn_test_actions']  = array();
$GLOBALS['dzn_test_filter']   = null;
$GLOBALS['dzn_test_options']  = array();
$GLOBALS['dzn_test_uploads']  = sys_get_temp_dir() . '/dzn-pwa-unit-' . getmypid();
$GLOBALS['dzn_test_upload_url'] = 'https://delnavazan.com/wp-content/uploads';

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['dzn_test_actions'][] = array( $hook, $callback, $priority );
}

function home_url( $path = '' ) {
	return rtrim( $GLOBALS['dzn_test_home_url'], '/' ) . $path;
}

function plugins_url( $path = '', $file = '' ) {
	return 'https://delnavazan.com/wp-content/plugins/delnavazan-platform/' . $path;
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}

function apply_filters( $hook, $value ) {
	return null === $GLOBALS['dzn_test_filter'] ? $value : $GLOBALS['dzn_test_filter'];
}

function get_theme_file_path( $path = '' ) {
	return '';
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['dzn_test_options'] ) ? $GLOBALS['dzn_test_options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['dzn_test_options'][ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['dzn_test_options'][ $name ] );
	return true;
}

function wp_upload_dir( $time = null, $create = true ) {
	return array(
		'basedir' => $GLOBALS['dzn_test_uploads'],
		'baseurl' => $GLOBALS['dzn_test_upload_url'],
		'error'   => false,
	);
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

require dirname( __DIR__ ) . '/src/Pwa/PwaSettings.php';
require dirname( __DIR__ ) . '/src/Pwa/PwaShell.php';
require dirname( __DIR__ ) . '/src/Core/Support/SeasonalBranding.php';

use Delnavazan\Platform\Core\Support\SeasonalBranding;
use Delnavazan\Platform\Pwa\PwaSettings;
use Delnavazan\Platform\Pwa\PwaShell;

$fail = static function ( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

/* Manifest: a root-scoped, standalone, RTL install. */
$manifest = PwaShell::manifest();
$fail( '/' === $manifest['id'], 'The install identity must stay stable at the site root' );
$fail( '/dashboard/' === $manifest['start_url'], 'The installed app must open the account dashboard' );
$fail( 'https://delnavazan.com/dashboard/' === PwaShell::startUrl(), 'The app entry URL must be the dashboard URL' );
$fail( '/' === $manifest['scope'], 'The manifest scope must cover the site root' );
$fail( 'standalone' === $manifest['display'], 'The installed app must open standalone' );
$fail( 'fa-IR' === $manifest['lang'] && 'rtl' === $manifest['dir'], 'The manifest must keep Persian RTL semantics' );
$fail( PwaShell::THEME_COLOR === $manifest['theme_color'], 'The manifest must publish the brand theme colour' );
$fail( PwaShell::BACKGROUND_COLOR === $manifest['background_color'], 'The manifest must publish the brand background' );
$fail( false === $manifest['prefer_related_applications'], 'The install must prefer the web app, not a store listing' );

$fail( 3 === count( $manifest['icons'] ), 'The manifest must carry the 192, 512 and maskable icons' );
$sizes = array();
foreach ( $manifest['icons'] as $icon ) {
	$fail( 0 === strpos( $icon['src'], 'https://delnavazan.com/wp-content/plugins/delnavazan-platform/assets/pwa/' ), 'Icon URLs must stay on the site origin' );
	$fail( 'image/png' === $icon['type'], 'Icons must be PNG' );
	$sizes[ $icon['sizes'] . ':' . $icon['purpose'] ] = true;
}
$fail( isset( $sizes['192x192:any'], $sizes['512x512:any'], $sizes['512x512:maskable'] ), 'Icon sizes and purposes must match the install contract' );

/* The same shell must work from a subdirectory install. */
$GLOBALS['dzn_test_home_url'] = 'https://example.test/academy';
$fail( '/academy/' === PwaShell::homePath(), 'A subdirectory install must scope to its own home path' );
$fail( '/academy/dashboard/' === PwaShell::startPath(), 'A subdirectory install must open its own dashboard path' );
$fail( 'https://example.test/academy/dashboard/' === PwaShell::startUrl(), 'A subdirectory install must use its own dashboard URL' );
$fail( 'https://example.test/academy/manifest.webmanifest' === PwaShell::manifestUrl(), 'The manifest URL must follow the home path' );
$fail( 0 === strpos( PwaShell::serviceWorkerUrl(), 'https://example.test/academy/sw.js?ver=' ), 'The worker URL must follow the home path and carry a release version' );
$GLOBALS['dzn_test_home_url'] = 'https://delnavazan.com';

/* Administrator settings drive the manifest, icons and cache version. */
$defaultCache = PwaShell::cacheVersion();
$fail( 'دلنوازان' === PwaSettings::name(), 'The bundled Persian identity must be the default app name' );
$fail( 'https://delnavazan.com/wp-content/plugins/delnavazan-platform/assets/pwa/icon-192.png' === PwaShell::assetUrl( 'icon-192.png' ), 'The bundled icon must be the fallback until a custom set exists' );

$iconDirectory = $GLOBALS['dzn_test_uploads'] . '/dzn-pwa';
mkdir( $iconDirectory, 0777, true );
foreach ( PwaSettings::ICON_FILES as $iconFile ) {
	file_put_contents( $iconDirectory . '/' . $iconFile, 'test-icon' );
}
update_option( PwaSettings::OPTION, array(
	'name'               => 'آکادمی نمونه',
	'short_name'         => 'نمونه',
	'description'        => 'توضیح نمونه برای نصب',
	'theme_color'        => '#112233',
	'background_color'   => '#445566',
	'logo_attachment_id' => 7,
	'updated_at'         => 10,
	'icons_updated_at'   => 20,
) );

$custom = PwaShell::manifest();
$fail( 'آکادمی نمونه' === $custom['name'] && 'نمونه' === $custom['short_name'], 'The manifest must use the administrator name and short name' );
$fail( 'توضیح نمونه برای نصب' === $custom['description'], 'The manifest must use the administrator description' );
$fail( '#112233' === $custom['theme_color'] && '#445566' === $custom['background_color'], 'The manifest must use the administrator colours' );
$fail( PwaSettings::hasCustomIcons(), 'A complete generated icon set must be recognized' );
$fail( 'https://delnavazan.com/wp-content/uploads/dzn-pwa/icon-512.png?ver=10-20' === PwaShell::assetUrl( 'icon-512.png' ), 'Custom icons must be served from uploads with a version stamp' );
$fail( $defaultCache !== PwaShell::cacheVersion(), 'A settings change must rotate the shell cache version' );

$saved = PwaSettings::save( array(
	'name'             => '<b>آکادمی تازه</b>',
	'short_name'       => '',
	'theme_color'      => 'not-a-colour',
	'background_color' => '#AABBCC',
) );
$fail( 'آکادمی تازه' === $saved['name'], 'Saved names must be sanitized' );
$fail( 'آکادمی تازه' === $saved['short_name'], 'An empty short name must fall back to the app name' );
$fail( PwaSettings::DEFAULT_THEME_COLOR === $saved['theme_color'], 'An invalid colour must fall back to the brand value' );
$fail( '#AABBCC' === $saved['background_color'], 'A valid colour must be normalized' );
$fail( $saved['updated_at'] > 10, 'A save must advance the settings version' );

/*
 * Seasonal branding: December and 1 January are Christmas, 2 January reverts.
 * The site clock is fixed here so the assertion is true in every month.
 */
if ( ! function_exists( 'wp_timezone' ) ) {
	function wp_timezone() {
		return new DateTimeZone( 'Australia/Sydney' );
	}
}

$seasonInstant = static function ( $date ) {
	return ( new DateTimeImmutable( $date, new DateTimeZone( 'Australia/Sydney' ) ) )->getTimestamp();
};

$fail( false === SeasonalBranding::isActive( $seasonInstant( '2026-11-30 23:59:59' ) ), 'November must keep the everyday brand' );
$fail( true === SeasonalBranding::isActive( $seasonInstant( '2026-12-01 00:00:00' ) ), 'December must open the Christmas brand' );
$fail( true === SeasonalBranding::isActive( $seasonInstant( '2027-01-01 23:59:59' ) ), 'New Year’s Day must keep the Christmas brand' );
$fail( false === SeasonalBranding::isActive( $seasonInstant( '2027-01-02 00:00:00' ) ), '2 January must restore the everyday brand' );

$november = $seasonInstant( '2026-11-30 23:59:59' );
$december = $seasonInstant( '2026-12-15 12:00:00' );
$januaryFirst = $seasonInstant( '2027-01-01 23:59:59' );
$januarySecond = $seasonInstant( '2027-01-02 00:00:00' );

$everydayIcon = PwaSettings::iconUrl( 'icon-192.png', $november );
$fail( false !== strpos( $everydayIcon, '/dzn-pwa/icon-192.png?ver=' ), 'The custom set must stay the everyday icon' );
$fail( $everydayIcon === PwaSettings::iconUrl( 'icon-192.png', $januarySecond ), 'The original icon must return on 2 January' );

$seasonalIcons = array(
	'icon-192.png'           => 'icon-192-christmas.png',
	'icon-512.png'           => 'icon-512-christmas.png',
	'icon-maskable-512.png'  => 'icon-maskable-512-christmas.png',
	'apple-touch-icon.png'   => 'apple-touch-icon-christmas.png',
);
foreach ( $seasonalIcons as $everydayFile => $seasonalFile ) {
	$path = dirname( __DIR__ ) . '/assets/pwa/' . $seasonalFile;
	$expected = 'https://delnavazan.com/wp-content/plugins/delnavazan-platform/assets/pwa/' . $seasonalFile . '?ver=' . filemtime( $path );
	$fail( $expected === PwaSettings::iconUrl( $everydayFile, $december ), 'December must serve the Christmas icon: ' . $seasonalFile );
	$fail( $expected === PwaSettings::iconUrl( $everydayFile, $januaryFirst ), '1 January must still serve the Christmas icon: ' . $seasonalFile );
}

PwaSettings::reset();
$fail( false === get_option( PwaSettings::OPTION, false ), 'Reset must remove the stored app settings' );
$fail( 'دلنوازان' === PwaShell::manifest()['name'], 'Reset must restore the bundled identity' );

/* Worker source: version substitution and the network-only boundary. */
$source = PwaShell::serviceWorkerSource();
$fail( false === strpos( $source, '__DZN_PWA_CACHE_VERSION__' ), 'The worker must never serve its placeholder' );
$fail( false !== strpos( $source, "const CACHE_VERSION = '" . PwaShell::cacheVersion() . "';" ), 'The worker must carry the computed cache version' );
$fail( 1 === preg_match( "/const CACHE_VERSION = '([a-f0-9]{12})';/", $source ), 'The cache version must be a 12-character digest' );
$fail( $source === PwaShell::serviceWorkerSource(), 'The worker source must be stable across requests' );

foreach ( array( '/wp-admin/', '/wp-login.php', '/wp-json/', '/admin-post.php', '/admin-ajax.php', '/login/', '/dashboard/', '/student-portal/', '/teacher-portal/', '/teacher-invitation/', '/student-account-claim/', '/admin-operations/', '/music-classroom/' ) as $private ) {
	$fail( false !== strpos( $source, "'" . $private . "'" ), 'The worker must keep this route network-only: ' . $private );
}
$fail( false !== strpos( $source, 'function isPublicAsset' ), 'The worker must classify cacheable public assets explicitly' );
$fail( false !== strpos( $source, "'/wp-content/themes/'" ) && false !== strpos( $source, "'/wp-content/plugins/'" ) && false !== strpos( $source, "'/wp-includes/'" ), 'The worker must cache shipped theme, plugin and core assets' );
$fail( false === strpos( $source, "'/wp-content/uploads/'" ), 'The worker must never cache learner uploads' );
$fail( false !== strpos( $source, "cacheControl.indexOf('no-store')" ), 'The worker must honour the site no-store contract' );
$fail( false !== strpos( $source, 'SKIP_WAITING' ), 'The worker must accept the reviewed update hand-off' );
$fail( false !== strpos( $source, 'self.clients.claim()' ), 'The first worker must take control without a second navigation' );
$fail( false !== strpos( $source, 'caches.delete' ), 'The worker must delete superseded shell caches' );

/* Cache invalidation is filterable for tests and emergency resets. */
$GLOBALS['dzn_test_filter'] = 'forced-version';
$fail( 'forced-version' === PwaShell::cacheVersion(), 'The cache version must be filterable' );
$fail( 'https://delnavazan.com/sw.js?ver=forced-version' === PwaShell::serviceWorkerUrl(), 'The worker URL must change with the cache version' );
$GLOBALS['dzn_test_filter'] = null;

/* Registration stays on the request boundary WordPress already uses. */
PwaShell::register();
$registered = false;
foreach ( $GLOBALS['dzn_test_actions'] as $action ) {
	if ( 'template_redirect' === $action[0]
		&& is_array( $action[1] )
		&& PwaShell::class === $action[1][0]
		&& 'serve' === $action[1][1]
		&& 0 === $action[2] ) {
		$registered = true;
	}
}
$fail( $registered, 'The app shell must be served before any theme rendering' );
$fail( method_exists( PwaShell::class, 'serve' ), 'The app shell must expose its request handler' );

foreach ( PwaSettings::ICON_FILES as $iconFile ) {
	@unlink( $iconDirectory . '/' . $iconFile );
}
@rmdir( $iconDirectory );

echo "PWA shell unit passed\n";
