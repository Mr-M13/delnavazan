<?php
/**
 * Phase 2 Setar pilot presentation: feature-flagged internal route, approved
 * catalogue projection, route-scoped assets and the Persian RTL view model.
 *
 * The pilot is disabled by default. With the flag off, /tuner/ is not a route,
 * no assets are enqueued and nothing is added to navigation.
 *
 * @package DelnavazanTheme
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function dzn_theme_tuner_pilot_enabled(): bool {
	$enabled = false;
	if ( class_exists( '\\Delnavazan\\Platform\\Tuner\\TunerFeatureFlags' ) ) {
		$enabled = \Delnavazan\Platform\Tuner\TunerFeatureFlags::pilotEnabled();
	}
	return (bool) apply_filters( 'dzn_theme_tuner_pilot_enabled', $enabled );
}

function dzn_theme_tuner_approved_catalogue_path(): string {
	$path = '';
	if ( defined( 'DZN_PLATFORM_DIR' ) ) {
		$path = rtrim( (string) DZN_PLATFORM_DIR, '/' ) . '/content/tuner/setar-approved.php';
	} else {
		$path = dirname( get_template_directory() ) . '/platform/content/tuner/setar-approved.php';
	}
	return (string) apply_filters( 'dzn_tuner_catalogue_path', $path );
}

function dzn_theme_tuner_pilot_catalogue(): ?array {
	if ( ! class_exists( '\\Delnavazan\\Platform\\Tuner\\TunerCatalogue' ) ) {
		return null;
	}
	$catalogue = \Delnavazan\Platform\Tuner\TunerCatalogue::load( dzn_theme_tuner_approved_catalogue_path() );
	return is_array( $catalogue ) ? $catalogue : null;
}

function dzn_theme_tuner_persian_index( int $number ): string {
	$digits = array( 1 => '۱', 2 => '۲', 3 => '۳', 4 => '۴', 5 => '۵', 6 => '۶', 7 => '۷', 8 => '۸', 9 => '۹' );
	return $digits[ $number ] ?? (string) $number;
}

function dzn_theme_send_tuner_pilot_headers(): void {
	if ( headers_sent() ) { return; }
	header( 'X-Robots-Tag: noindex, nofollow', true );
	header( 'Cache-Control: no-store, private, max-age=0', true );
	header( 'Pragma: no-cache', true );
	header( 'Referrer-Policy: same-origin', true );
	header( 'X-Frame-Options: SAMEORIGIN', true );
	header( "Content-Security-Policy: frame-ancestors 'self'", true );
}

function dzn_theme_tuner_messages(): array {
	return array(
		'presetCleared'       => 'کوک انتخاب‌شده با دستگاه یا آواز جدید سازگار نیست؛ لطفاً یک کوک تازه انتخاب کنید.',
		'presetRequired'      => 'برای شروع، یک کوک انتخاب کنید.',
		'listeningStarted'    => 'شنیدن آغاز شد.',
		'listeningStopped'    => 'شنیدن متوقف شد.',
		'listeningBackground' => 'شنیدن به دلیل خروج از صفحه یا رفتن به پس‌زمینه متوقف شد؛ برای ادامه دوباره شروع شنیدن را بزنید.',
		'weakSignal'          => 'صدای کافی شنیده نمی‌شود؛ سیم را جداگانه و محکم‌تر به صدا درآورید.',
		'clippedSignal'       => 'صدا بیش از حد بلند است؛ کمی دورتر از ساز بنوازید.',
		'mixedSignal'         => 'صدای بیش از یک سیم یا صدای نامشخص شنیده شد؛ فقط یک سیم را به صدا درآورید.',
		'ambiguousPitch'      => 'نت اندازه‌گیری‌شده با نت هدف هم‌خوان نیست؛ سیم و گوشی مشخص‌شده را بررسی کنید.',
		'noStablePitch'       => 'نت پایدار و روشنی شنیده نشد؛ سیم انتخاب‌شده را دوباره به صدا درآورید.',
		'belowTarget'         => 'صدا از نت هدف پایین‌تر است. سیم و گوشی مشخص‌شده را بررسی کنید.',
		'aboveTarget'         => 'صدا از نت هدف بالاتر است. سیم و گوشی مشخص‌شده را بررسی کنید.',
		'inTolerance'         => 'صدا نزدیک نت هدف است؛ کمی پایدار نگه دارید.',
		'tuned'               => 'سیم انتخاب‌شده کوک شد.',
		'recheckAll'          => 'همهٔ سیم‌ها برای بازبینی علامت‌گذاری شدند. هر سیم باید با صدای تازه دوباره بررسی شود.',
		'referencePlaying'    => 'نت مرجع در حال پخش است؛ پس از پایان آن سیم را دوباره به صدا درآورید.',
		'referenceStopped'    => 'پخش نت مرجع پایان یافت؛ اکنون سیم را دوباره به صدا درآورید.',
		'micRequesting'       => 'در حال درخواست دسترسی میکروفون…',
		'micDenied'           => 'دسترسی میکروفون داده نشد. برای شنیدن، اجازهٔ میکروفون را در مرورگر فعال کنید.',
		'micNoDevice'         => 'میکروفونی یافت نشد. اتصال میکروفون را بررسی کنید.',
		'micBusy'             => 'میکروفون در دسترس نیست یا در برنامهٔ دیگری استفاده می‌شود.',
		'micSuspended'        => 'صدای مرورگر آماده نشد؛ دوباره شروع شنیدن را بزنید.',
		'micInsecure'         => 'برای شنیدن، صفحه باید با HTTPS باز شود.',
		'micInterrupted'      => 'شنیدن قطع شد؛ دوباره شروع شنیدن را بزنید.',
		'micUnavailable'      => 'شنیدن صدای میکروفون در این مرورگر ممکن نیست.',
		'referenceUnavailable' => 'پخش نت مرجع ممکن نشد؛ دوباره تلاش کنید یا سیم را با نت مرجع دیگری بررسی کنید.',
		'outOfRange'          => 'صدای شنیده‌شده خارج از محدودهٔ قابل‌اعتماد این سیم است؛ سیم انتخاب‌شده را دوباره و به‌تنهایی به صدا درآورید.',
		'freshOnsetRequired'  => 'برای شروع دوباره، پس از سکوت سیم انتخاب‌شده را تازه به صدا درآورید.',
		'allTuned'            => 'هر چهار سیم کوک شد.',
		'advancedToggle'      => 'نمای پیشرفته',
	);
}

function dzn_theme_tuner_scripts_config( ?array $catalogue ): array {
	return array(
		'mode'            => 'pilot',
		'catalogue'       => $catalogue,
		'windowSize'      => 4096,
		'frameCadenceMs'  => 50,
		'copy'            => is_array( $catalogue['copy'] ?? null ) ? $catalogue['copy'] : array(
			'isolated_string'  => 'سیم انتخاب‌شده را به‌تنهایی به صدا درآورید',
			'verify_string_peg' => 'سیم و گوشی مشخص‌شده را بررسی کنید',
		),
		'messages'        => dzn_theme_tuner_messages(),
		'statusLabels'    => array(
			'not_started' => 'شروع نشده',
			'tuned'       => 'کوک شده',
			'recheck'     => 'نیاز به بازبینی',
		),
	);
}

function dzn_theme_render_tuner_route(): void {
	$catalogue = dzn_theme_tuner_pilot_catalogue();
	get_template_part( 'template-parts/tuner/pilot', null, array( 'catalogue' => $catalogue ) );
}

function dzn_theme_enqueue_tuner_assets(): void {
	if ( ! dzn_theme_is_route( 'tuner' ) ) {
		return;
	}
	$version = wp_get_theme()->get( 'Version' );
	$css_path = get_theme_file_path( 'assets/css/tuner-pilot.css' );
	wp_enqueue_style(
		'delnavazan-tuner-pilot',
		get_theme_file_uri( 'assets/css/tuner-pilot.css' ),
		array( 'delnavazan-theme' ),
		file_exists( $css_path ) ? (string) filemtime( $css_path ) : $version
	);
	$js_path = get_theme_file_path( 'assets/js/tuner-pilot.js' );
	wp_enqueue_script(
		'delnavazan-tuner-pilot',
		get_theme_file_uri( 'assets/js/tuner-pilot.js' ),
		array(),
		file_exists( $js_path ) ? (string) filemtime( $js_path ) : $version,
		array( 'strategy' => 'defer', 'in_footer' => true )
	);
	$catalogue = dzn_theme_tuner_pilot_catalogue();
	wp_localize_script(
		'delnavazan-tuner-pilot',
		'dznTunerPilot',
		dzn_theme_tuner_scripts_config( $catalogue )
	);
}
add_action( 'wp_enqueue_scripts', 'dzn_theme_enqueue_tuner_assets', 22 );

function dzn_theme_tuner_script_module_tag( $tag, $handle, $src ) {
	if ( 'delnavazan-tuner-pilot' !== $handle ) {
		return $tag;
	}
	if ( false !== strpos( $tag, 'type=' ) ) {
		return $tag;
	}
	return (string) preg_replace( '/^<script /', '<script type="module" ', (string) $tag, 1 );
}
add_filter( 'script_loader_tag', 'dzn_theme_tuner_script_module_tag', 10, 3 );
