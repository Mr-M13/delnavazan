<?php
/**
 * Public brand and contact identity for theme templates.
 *
 * The authoritative values live in the Platform `BrandIdentity` class. The small fallback below only
 * keeps the public footer renderable if the Platform plugin is momentarily unavailable; a contract
 * test asserts it never drifts from the Platform values.
 *
 * @package DelnavazanTheme
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @return array<string,mixed>
 */
function dzn_theme_brand_identity() {
	static $identity = null;
	if ( is_array( $identity ) ) { return $identity; }

	$class = '\\Delnavazan\\Platform\\Core\\Support\\BrandIdentity';
	if ( class_exists( $class ) ) {
		$identity = array(
			'name'            => $class::PERSIAN_NAME,
			'name_en'         => $class::ENGLISH_NAME,
			'tagline'         => $class::TAGLINE,
			'tagline_en'      => $class::TAGLINE_EN,
			'greeting'        => $class::GREETING,
			'phone_e164'      => $class::PHONE_E164,
			'phone_display'   => $class::PHONE_DISPLAY,
			'phone_href'      => $class::PHONE_HREF,
			'whatsapp_e164'   => $class::WHATSAPP_E164,
			'whatsapp_url'    => $class::WHATSAPP_URL,
			'support_email'   => $class::SUPPORT_EMAIL,
			'support_mailto'  => $class::SUPPORT_MAILTO,
			'teacher_contact_label'   => $class::TEACHER_CONTACT_LABEL,
			'teacher_contact_display' => $class::TEACHER_CONTACT_DISPLAY,
			'teacher_contact_href'    => $class::TEACHER_CONTACT_HREF,
			'site_url'        => $class::SITE_URL,
			'instagram_url'   => $class::INSTAGRAM_URL,
			'contact_links'   => $class::contactLinks(),
		);
		return $identity;
	}

	$identity = array(
		'name'           => 'دلنوازان',
		'name_en'        => 'Delnavazan',
		'tagline'        => 'موسیقی ایرانی؛ برای ایرانیان دور از وطن',
		'tagline_en'     => 'Persian music; for Iranians away from home',
		'greeting'       => 'درود',
		'phone_e164'     => '+61413413004',
		'phone_display'  => '+61 413 413 004',
		'phone_href'     => 'tel:+61413413004',
		'whatsapp_e164'  => '+61413413004',
		'whatsapp_url'   => 'https://wa.me/61413413004',
		'support_email'  => 'admin@delnavazan.com',
		'support_mailto' => 'mailto:admin@delnavazan.com',
		'teacher_contact_label'   => 'مدیر هنری دلنوازان (ایران)',
		'teacher_contact_display' => '09101401910',
		'teacher_contact_href'    => 'tel:+989101401910',
		'site_url'       => 'https://delnavazan.com',
		'instagram_url'  => 'https://www.instagram.com/insta.delnavazan/',
		'contact_links'  => array(),
	);
	return $identity;
}

/**
 * Whether the shared seasonal brand window is open.
 *
 * The Platform SeasonalBranding class owns the dates, so the public logo and
 * the installable app icons can never disagree about when Christmas starts or
 * ends.
 */
function dzn_theme_seasonal_logo_active() {
	static $active = null;
	if ( is_bool( $active ) ) { return $active; }

	$class = '\\Delnavazan\\Platform\\Core\\Support\\SeasonalBranding';
	$active = class_exists( $class ) && $class::isActive();
	return $active;
}

/** The theme-relative logo file for the current season. */
function dzn_theme_logo_file() {
	$seasonal = 'assets/images/delnavazan-logo-christmas.png';
	if ( dzn_theme_seasonal_logo_active() && file_exists( get_theme_file_path( $seasonal ) ) ) {
		return $seasonal;
	}
	return 'assets/images/delnavazan-logo.png';
}

/** The absolute path of the logo the current season should render. */
function dzn_theme_logo_path() {
	return get_theme_file_path( dzn_theme_logo_file() );
}

/** The public URL of the logo the current season should render. */
function dzn_theme_logo_uri() {
	return get_theme_file_uri( dzn_theme_logo_file() );
}

/** A WhatsApp deep link with an optional pre-filled customer message. */
function dzn_theme_whatsapp_link( $message = '' ) {
	$brand   = dzn_theme_brand_identity();
	$message = trim( (string) $message );
	return '' === $message
		? (string) $brand['whatsapp_url']
		: (string) $brand['whatsapp_url'] . '?text=' . rawurlencode( $message );
}
