<?php
/**
 * Public cookie and marketing-consent controls.
 *
 * The theme owns the accessible banner/dialog and the client-side Meta Pixel loader gate. No
 * advertising script, cookie or event is created until a visitor explicitly chooses Accept.
 * Rejecting or withdrawing only changes that optional preference and never blocks booking or portal
 * functionality.
 *
 * @package DelnavazanTheme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Load the consent controller and presentation assets on front-end pages.
 */
function dzn_theme_consent_assets() {
	$version = wp_get_theme()->get( 'Version' );
	$css_path = get_theme_file_path( 'assets/css/consent.css' );
	$js_path  = get_theme_file_path( 'assets/js/consent.js' );

	wp_enqueue_style(
		'delnavazan-consent',
		get_theme_file_uri( 'assets/css/consent.css' ),
		array( 'delnavazan-theme' ),
		file_exists( $css_path ) ? (string) filemtime( $css_path ) : $version
	);

	wp_enqueue_script(
		'delnavazan-consent',
		get_theme_file_uri( 'assets/js/consent.js' ),
		array(),
		file_exists( $js_path ) ? (string) filemtime( $js_path ) : $version,
		array( 'strategy' => 'defer', 'in_footer' => true )
	);

	$cookie_name = 'dzn_marketing_consent';
	if ( class_exists( '\\Delnavazan\\Platform\\Integrations\\MetaPixel' ) ) {
		$cookie_name = \Delnavazan\Platform\Integrations\MetaPixel::CONSENT_COOKIE;
	}

	wp_localize_script(
		'delnavazan-consent',
		'dznConsentConfig',
		array(
			'cookieName'        => $cookie_name,
			'cookieMaxAge'      => 15552000,
			'facebookScriptUrl' => 'https://connect.facebook.net/en_US/fbevents.js',
			'strings'           => array(
				'unset'    => __( 'هنوز انتخابی ثبت نشده است؛ تبلیغات غیرفعال است. · No choice saved yet; advertising is off.', 'delnavazan-theme' ),
				'accepted' => __( 'رضایت بازاریابی فعال است. · Marketing consent is accepted.', 'delnavazan-theme' ),
				'denied'   => __( 'رضایت بازاریابی رد شده است. · Marketing consent is denied.', 'delnavazan-theme' ),
			),
		)
	);
}
add_action( 'wp_enqueue_scripts', 'dzn_theme_consent_assets', 23 );

/**
 * Persistent Cookie settings trigger rendered with the footer policy links.
 */
function dzn_theme_consent_settings_button() {
	?>
	<button type="button" class="site-footer__policy-button" data-dzn-consent-open>
		<?php esc_html_e( 'تنظیمات کوکی‌ها', 'delnavazan-theme' ); ?> <span lang="en">Cookie settings</span>
	</button>
	<?php
}

/**
 * Render the non-modal first-visit banner and accessible Cookie settings dialog.
 *
 * Both controls are marked with button semantics and native dialog behaviour; the script keeps
 * every tracking action inactive unless the explicit accepted cookie is present.
 */
function dzn_theme_consent_ui() {
	$privacy_url = home_url( '/privacy-policy/' );
	$cookie_url  = home_url( '/cookie-policy/' );
	?>
	<aside id="dzn-consent-banner" class="dzn-consent" role="region" aria-label="<?php esc_attr_e( 'رضایت کوکی‌های بازاریابی', 'delnavazan-theme' ); ?>" data-dzn-consent-banner hidden>
		<div class="dzn-consent__inner">
			<p class="dzn-consent__copy">
				<?php esc_html_e( 'ما فقط با رضایت شما از Meta Pixel برای اندازه‌گیری تبلیغات استفاده می‌کنیم. رد کردن یا پس گرفتن رضایت، ثبت درخواست کلاس، پرداخت یا استفاده از پرتال را تغییر نمی‌دهد.', 'delnavazan-theme' ); ?>
				<a href="<?php echo esc_url( $cookie_url ); ?>"><?php esc_html_e( 'سیاست کوکی‌ها', 'delnavazan-theme' ); ?></a>
				·
				<a href="<?php echo esc_url( $privacy_url ); ?>"><?php esc_html_e( 'سیاست حریم خصوصی', 'delnavazan-theme' ); ?></a>
			</p>
			<div class="dzn-consent__actions">
				<button type="button" class="dzn-button dzn-button--small" data-dzn-consent-choice="accepted"><?php esc_html_e( 'پذیرفتن', 'delnavazan-theme' ); ?> <span lang="en">Accept</span></button>
				<button type="button" class="dzn-button dzn-button--secondary dzn-button--small" data-dzn-consent-choice="denied"><?php esc_html_e( 'رد کردن', 'delnavazan-theme' ); ?> <span lang="en">Reject</span></button>
				<button type="button" class="dzn-consent__link" data-dzn-consent-open><?php esc_html_e( 'تنظیمات کوکی‌ها', 'delnavazan-theme' ); ?> <span lang="en">Cookie settings</span></button>
			</div>
		</div>
	</aside>
	<dialog id="dzn-consent-dialog" class="dzn-consent__dialog" aria-labelledby="dzn-consent-dialog-title" aria-describedby="dzn-consent-dialog-desc" data-dzn-consent-dialog>
		<h2 id="dzn-consent-dialog-title"><?php esc_html_e( 'تنظیمات کوکی‌ها و رضایت بازاریابی', 'delnavazan-theme' ); ?> <span lang="en">Cookie settings and marketing consent</span></h2>
		<p id="dzn-consent-dialog-desc"><?php esc_html_e( 'Meta Pixel فقط پس از پذیرش صریح شما بارگذاری می‌شود و می‌تواند کوکی‌های تبلیغاتی مانند _fbp و _fbc را تنظیم کند. هیچ اسکریپت، کوکی تبلیغاتی یا رویداد Meta پیش از پذیرش شما ایجاد نمی‌شود. می‌توانید هر زمان رضایت خود را پس بگیرید؛ این کار روی کارکرد اصلی آکادمی اثری ندارد.', 'delnavazan-theme' ); ?></p>
		<p class="dzn-consent__state" data-dzn-consent-state role="status" aria-live="polite"></p>
		<div class="dzn-consent__actions">
			<button type="button" class="dzn-button dzn-button--small" data-dzn-consent-choice="accepted"><?php esc_html_e( 'پذیرفتن', 'delnavazan-theme' ); ?> <span lang="en">Accept</span></button>
			<button type="button" class="dzn-button dzn-button--secondary dzn-button--small" data-dzn-consent-choice="denied"><?php esc_html_e( 'رد کردن', 'delnavazan-theme' ); ?> <span lang="en">Reject</span></button>
			<button type="button" class="dzn-button dzn-button--secondary dzn-button--small" data-dzn-consent-withdraw hidden><?php esc_html_e( 'پس گرفتن رضایت', 'delnavazan-theme' ); ?> <span lang="en">Withdraw consent</span></button>
			<button type="button" class="dzn-consent__link" data-dzn-consent-close><?php esc_html_e( 'بستن', 'delnavazan-theme' ); ?> <span lang="en">Close</span></button>
		</div>
	</dialog>
	<?php
}
