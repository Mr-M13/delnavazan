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
$expect( false !== strpos( $pwa, "'dznPwa'" ), 'The worker configuration must be localized to the theme script.' );
$expect( false !== strpos( $pwa, 'serviceWorkerUrl' ), 'The theme must register the Platform-served worker URL.' );

$script = $read( $repo . '/theme/assets/js/pwa.js' );
$expect( false !== strpos( $script, 'navigator.serviceWorker' ), 'The front end must register the worker.' );
$expect( false !== strpos( $script, '.register(config.serviceWorkerUrl' ), 'Registration must use the localized worker URL.' );
$expect( false !== strpos( $script, 'updatefound' ), 'The front end must detect a waiting worker.' );
$expect( false !== strpos( $script, 'SKIP_WAITING' ), 'The front end must hand off to the reviewed waiting worker.' );
$expect( false !== strpos( $script, 'controllerchange' ), 'The page must reload once the new worker controls it.' );

$shell = $read( $root . '/src/Pwa/PwaShell.php' );
$expect( false !== strpos( $shell, "MANIFEST_PATH = '/manifest.webmanifest'" ), 'The manifest must be served at the install root.' );
$expect( false !== strpos( $shell, "SERVICE_WORKER_PATH = '/sw.js'" ), 'The worker must be served at the install root.' );
$expect( false !== strpos( $shell, "'?ver=' . rawurlencode(self::cacheVersion())" ), 'The worker URL must carry a release version so a CDN cannot pin an old worker.' );
$expect( false !== strpos( $shell, "'application/manifest+json; charset=utf-8'" ), 'The manifest must use its registered media type.' );
$expect( false !== strpos( $shell, "'text/javascript; charset=utf-8'" ), 'The worker must use a JavaScript media type.' );
$expect( false !== strpos( $shell, "'no-cache, max-age=0, must-revalidate'" ), 'Both shell resources must revalidate on every release.' );
$expect( false !== strpos( $shell, "'X-Content-Type-Options: nosniff'" ), 'The shell responses must not be sniffed.' );
$expect( false !== strpos( $shell, 'status_header( 200 );' ), 'The shell must replace the unresolved WordPress 404 with an explicit 200.' );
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

/* The production package must ship the shell assets, not only their PHP route. */
$deploy = $read( $repo . '/deployment/production-deploy.sh' );
$expect( 1 === preg_match( '/readonly -a PLATFORM_PATHS=\((.*?)\)\s*readonly -a THEME_PATHS/s', $deploy, $platform_paths ), 'The production package path list must stay discoverable.' );
foreach ( array( 'platform/delnavazan-platform.php', 'platform/src', 'platform/content', 'platform/assets' ) as $path ) {
	$expect( false !== strpos( $platform_paths[1], $path ), 'The production package must include ' . $path . '.' );
}

echo "PWA shell contract passed\n";
