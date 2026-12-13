<?php
/**
 * Installable app-shell presentation.
 *
 * The Platform owns the manifest, the settings and the service worker; this
 * file only adds the document head tags, the install affordance and the worker
 * registration. Every value is read from the Platform so the install surface
 * cannot drift from the administrator's saved identity.
 *
 * @package DelnavazanTheme
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function dzn_theme_pwa_head() {
	if ( is_admin() || ! class_exists( '\\Delnavazan\\Platform\\Pwa\\PwaShell' ) ) { return; }
	$shell    = '\\Delnavazan\\Platform\\Pwa\\PwaShell';
	$settings = '\\Delnavazan\\Platform\\Pwa\\PwaSettings';
	$color    = class_exists( $settings ) ? $settings::themeColor() : $shell::THEME_COLOR;
	?>
	<link rel="manifest" href="<?php echo esc_url( $shell::manifestUrl() ); ?>">
	<meta name="theme-color" content="<?php echo esc_attr( $color ); ?>">
	<meta name="application-name" content="<?php echo esc_attr( $shell::appName() ); ?>">
	<meta name="mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-title" content="<?php echo esc_attr( $shell::appName() ); ?>">
	<link rel="apple-touch-icon" sizes="180x180" href="<?php echo esc_url( $shell::assetUrl( 'apple-touch-icon.png' ) ); ?>">
	<?php if ( function_exists( 'dzn_theme_seasonal_logo_active' ) && dzn_theme_seasonal_logo_active() ) : ?>
		<link rel="icon" sizes="192x192" href="<?php echo esc_url( $shell::assetUrl( 'icon-192.png' ) ); ?>">
	<?php endif; ?>
	<?php
}
add_action( 'wp_head', 'dzn_theme_pwa_head', 2 );

/**
 * Keep the saved WordPress Site Icon from overriding the seasonal mark in the
 * browser tab and on iOS home screens while the Christmas window is active.
 *
 * WordPress prints its own icon tags late in the document head. Re-point every
 * tag at the seasonal PWA icon set so the last tag a browser reads is still the
 * Christmas mark; outside the window the saved Site Icon is untouched.
 *
 * @param string[] $meta_tags Site icon meta tags.
 * @return string[]
 */
function dzn_theme_pwa_seasonal_site_icon_meta_tags( $meta_tags ) {
	if ( ! is_array( $meta_tags ) || ! function_exists( 'dzn_theme_seasonal_logo_active' ) || ! dzn_theme_seasonal_logo_active() ) {
		return $meta_tags;
	}
	if ( ! class_exists( '\\Delnavazan\\Platform\\Pwa\\PwaShell' ) ) {
		return $meta_tags;
	}

	$shell = '\\Delnavazan\\Platform\\Pwa\\PwaShell';
	$icons = array(
		'32x32'   => $shell::assetUrl( 'icon-192.png' ),
		'180x180' => $shell::assetUrl( 'apple-touch-icon.png' ),
		'192x192' => $shell::assetUrl( 'icon-192.png' ),
		'270x270' => $shell::assetUrl( 'icon-512.png' ),
	);
	foreach ( $meta_tags as $index => $tag ) {
		$icon = $icons['32x32'];
		if ( false !== strpos( $tag, 'apple-touch-icon' ) ) {
			$icon = $icons['180x180'];
		} elseif ( false !== strpos( $tag, 'msapplication-TileImage' ) ) {
			$icon = $icons['270x270'];
		} elseif ( preg_match( '/sizes="([^"]+)"/', $tag, $matches ) && isset( $icons[ $matches[1] ] ) ) {
			$icon = $icons[ $matches[1] ];
		}
		if ( '' === $icon ) {
			continue;
		}
		$meta_tags[ $index ] = (string) preg_replace( '/(href|content)="[^"]*"/', '$1="' . esc_url( $icon ) . '"', $tag, 1 );
	}
	return $meta_tags;
}
add_filter( 'site_icon_meta_tags', 'dzn_theme_pwa_seasonal_site_icon_meta_tags' );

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
			'startUrl'         => $shell::startUrl(),
			'installLabel'     => 'نصب برنامه',
			'iosInstallLabel'  => 'افزودن به صفحه اصلی',
		)
	);
}
add_action( 'wp_enqueue_scripts', 'dzn_theme_pwa_assets' );

/**
 * The fallback instructions for browsers that do not expose an install prompt,
 * and for iPhone/iPad where installation is always a browser menu action. Chrome,
 * Safari and other iOS browsers each expose a different Add to Home Screen path.
 */
function dzn_theme_pwa_install_help() {
	if ( is_admin() || ! class_exists( '\\Delnavazan\\Platform\\Pwa\\PwaShell' ) ) { return; }
	?>
	<dialog class="dzn-pwa-install-help" data-dzn-install-help aria-labelledby="dzn-pwa-install-title">
		<div class="dzn-pwa-install-help__inner">
			<button type="button" class="dzn-pwa-install-help__close-x" data-dzn-install-close aria-label="<?php esc_attr_e( 'بستن', 'delnavazan-theme' ); ?>">&times;</button>
			<h2 id="dzn-pwa-install-title"><?php esc_html_e( 'نصب دلنوازان روی دستگاه', 'delnavazan-theme' ); ?></h2>
			<p><?php esc_html_e( 'دلنوازان را مثل یک برنامه روی صفحهٔ اصلی نگه دارید و بدون نوار مرورگر باز کنید.', 'delnavazan-theme' ); ?></p>
			<ol class="dzn-pwa-install-help__steps">
				<li data-dzn-install-device="ios-safari"><strong><?php esc_html_e( 'Safari در iPhone و iPad:', 'delnavazan-theme' ); ?></strong> <?php esc_html_e( 'دکمهٔ اشتراک‌گذاری را بزنید و «افزودن به صفحهٔ خانه» را انتخاب کنید.', 'delnavazan-theme' ); ?></li>
				<li data-dzn-install-device="ios-chrome"><strong><?php esc_html_e( 'Chrome در iPhone و iPad:', 'delnavazan-theme' ); ?></strong> <?php esc_html_e( 'کنار نوار نشانی روی آیکن اشتراک‌گذاری بزنید و «Add to Home Screen» را انتخاب کنید.', 'delnavazan-theme' ); ?></li>
				<li data-dzn-install-device="ios-other"><strong><?php esc_html_e( 'مرورگر دیگر در iPhone و iPad:', 'delnavazan-theme' ); ?></strong> <?php esc_html_e( 'اگر گزینهٔ «Add to Home Screen» را در منوی اشتراک می‌بینید انتخاب کنید؛ در غیر این صورت این صفحه را در Safari باز کنید.', 'delnavazan-theme' ); ?></li>
				<li data-dzn-install-device="android"><strong><?php esc_html_e( 'Android:', 'delnavazan-theme' ); ?></strong> <?php esc_html_e( 'در Chrome منوی سه‌نقطه را باز کنید و «نصب برنامه» یا «افزودن به صفحهٔ اصلی» را انتخاب کنید.', 'delnavazan-theme' ); ?></li>
				<li data-dzn-install-device="desktop"><strong><?php esc_html_e( 'رایانه:', 'delnavazan-theme' ); ?></strong> <?php esc_html_e( 'در Chrome یا Edge روی آیکن نصب در نوار آدرس بزنید.', 'delnavazan-theme' ); ?></li>
			</ol>
			<p class="dzn-pwa-install-help__note"><?php esc_html_e( 'پس از نصب، برنامه با همان نشانی سایت و همیشه در نسخهٔ تازه باز می‌شود.', 'delnavazan-theme' ); ?></p>
			<button type="button" class="dzn-pwa-install-help__close" data-dzn-install-close><?php esc_html_e( 'بستن', 'delnavazan-theme' ); ?></button>
		</div>
	</dialog>
	<?php
}
add_action( 'wp_footer', 'dzn_theme_pwa_install_help' );

/**
 * The account install banner.
 *
 * The public header no longer offers installation. This banner is the only
 * install affordance and it renders inside the signed-in Student and Teacher
 * portals. It starts hidden so a browser that cannot install, or an installed
 * app window, never sees a dead action; pwa.js reveals it when the native
 * prompt is available or when iOS needs its Share-menu fallback.
 */
function dzn_theme_pwa_install_banner() {
	if ( is_admin() || ! is_user_logged_in() || ! class_exists( '\\Delnavazan\\Platform\\Pwa\\PwaShell' ) ) { return; }
	?>
	<div class="dzn-container dzn-install-banner__wrap">
		<aside class="dzn-install-banner" data-dzn-install-surface hidden aria-labelledby="dzn-install-banner-title">
			<button type="button" class="dzn-install-banner__action" data-dzn-install-app aria-label="<?php esc_attr_e( 'نصب برنامه', 'delnavazan-theme' ); ?>">
				<svg class="dzn-install-banner__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false" width="22" height="22"><path d="M12 3v11m0 0 4-4m-4 4-4-4M5 20h14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path></svg>
				<span class="dzn-install-banner__copy">
					<strong id="dzn-install-banner-title" class="dzn-install-banner__title"><?php esc_html_e( 'اپلیکیشن دلنوازان را نصب کنید', 'delnavazan-theme' ); ?></strong>
					<span class="dzn-install-banner__text"><?php esc_html_e( 'برای ورود سریع به حساب و کلاس‌ها، همین‌جا بزنید تا دلنوازان روی دستگاه شما نصب شود.', 'delnavazan-theme' ); ?></span>
				</span>
				<span class="dzn-install-banner__cta" data-dzn-install-label><?php esc_html_e( 'نصب برنامه', 'delnavazan-theme' ); ?></span>
			</button>
			<button type="button" class="dzn-install-banner__dismiss" data-dzn-install-dismiss aria-label="<?php esc_attr_e( 'بستن پیشنهاد نصب', 'delnavazan-theme' ); ?>">&times;</button>
		</aside>
	</div>
	<?php
}
