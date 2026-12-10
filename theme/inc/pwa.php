<?php
/**
 * Installable app-shell presentation.
 *
 * The Platform owns the manifest and the service worker; this file only adds
 * the document head tags and registers the worker from the public front end.
 * Every value is read from PwaShell so the install surface cannot drift.
 *
 * @package DelnavazanTheme
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function dzn_theme_pwa_head() {
	if ( is_admin() || ! class_exists( '\\Delnavazan\\Platform\\Pwa\\PwaShell' ) ) { return; }
	$shell = '\\Delnavazan\\Platform\\Pwa\\PwaShell';
	?>
	<link rel="manifest" href="<?php echo esc_url( $shell::manifestUrl() ); ?>">
	<meta name="theme-color" content="<?php echo esc_attr( $shell::THEME_COLOR ); ?>">
	<meta name="application-name" content="<?php echo esc_attr( $shell::appName() ); ?>">
	<meta name="mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-title" content="<?php echo esc_attr( $shell::appName() ); ?>">
	<link rel="apple-touch-icon" sizes="180x180" href="<?php echo esc_url( $shell::assetUrl( 'apple-touch-icon.png' ) ); ?>">
	<?php
}
add_action( 'wp_head', 'dzn_theme_pwa_head', 2 );

function dzn_theme_pwa_assets() {
	if ( ! class_exists( '\\Delnavazan\\Platform\\Pwa\\PwaShell' ) ) { return; }
	$shell = '\\Delnavazan\\Platform\\Pwa\\PwaShell';
	$path  = get_theme_file_path( 'assets/js/pwa.js' );
	wp_enqueue_script(
		'delnavazan-pwa',
		get_theme_file_uri( 'assets/js/pwa.js' ),
		array(),
		file_exists( $path ) ? (string) filemtime( $path ) : wp_get_theme()->get( 'Version' ),
		array( 'strategy' => 'defer', 'in_footer' => true )
	);
	wp_localize_script(
		'delnavazan-pwa',
		'dznPwa',
		array(
			'serviceWorkerUrl' => $shell::serviceWorkerUrl(),
			'scope'            => $shell::homePath(),
			'updateLabel'      => 'نسخهٔ تازه در دسترس است — بازخوانی',
		)
	);
}
add_action( 'wp_enqueue_scripts', 'dzn_theme_pwa_assets' );
