<?php
/**
 * Unit harness for the public privacy-page processor disclosure correction.
 *
 * The reviewed policy source names Meta for WhatsApp and SMS.ir for SMS. An
 * already-published WordPress page can still carry the retired provider's
 * sentence until it is republished; the public rendering must never repeat it.
 * This harness proves the correction matches only the exact reviewed phrases,
 * works without `is_page()` (REST and feed renderings), and leaves unrelated
 * content untouched.
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['dzn_provider_disclosure_is_privacy'] = false;

function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function is_page( $slug ): bool {
	return $GLOBALS['dzn_provider_disclosure_is_privacy'] && 'privacy-policy' === $slug;
}

require_once dirname( __DIR__, 2 ) . '/theme/inc/legal.php';

$fail = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "legal-provider-disclosure-unit: FAIL: {$message}\n" );
		exit( 1 );
	}
};

$legacy_fa = '<p>... Stripe (پرداخت)، Google (تقویم و Meet)، Telnyx (واتساپ و پیامک)، Cloudflare ...</p>';
$legacy_en = '<p>... Stripe, Google, Telnyx (WhatsApp and SMS), Cloudflare ...</p>';
$current   = '<p>... Stripe, Meta (واتساپ), SMS.ir (پیامک), Cloudflare ...</p>';

$GLOBALS['dzn_provider_disclosure_is_privacy'] = true;
$corrected = dzn_theme_legal_public_provider_disclosure( $legacy_fa );
$fail( false === stripos( $corrected, 'telnyx' ), 'privacy page still renders the retired provider name' );
$fail( false !== strpos( $corrected, 'Meta (واتساپ) و SMS.ir (پیامک)' ), 'privacy page does not render the reviewed processors' );
$fail( $corrected === dzn_theme_legal_public_provider_disclosure( $corrected ), 'correction must be idempotent' );

$corrected_en = dzn_theme_legal_public_provider_disclosure( $legacy_en );
$fail( false === stripos( $corrected_en, 'telnyx' ), 'English privacy copy still renders the retired provider name' );
$fail( false !== strpos( $corrected_en, 'Meta (WhatsApp) and SMS.ir (SMS)' ), 'English privacy copy does not render the reviewed processors' );
$fail( dzn_theme_legal_public_provider_disclosure( $current ) === $current, 'current copy must pass through unchanged' );

$GLOBALS['dzn_provider_disclosure_is_privacy'] = false;
$rest_corrected = dzn_theme_legal_public_provider_disclosure( $legacy_fa );
$fail( false === stripos( $rest_corrected, 'telnyx' ), 'REST/feed rendering still exposes the retired provider name' );
$fail( dzn_theme_legal_public_provider_disclosure( $current ) === $current, 'unrelated page content must pass through unchanged' );

$excerpt = dzn_theme_legal_public_provider_excerpt( $legacy_fa );
$fail( false === stripos( $excerpt, 'telnyx' ), 'search/archive excerpt still renders the retired provider name' );
$fail( false !== strpos( $excerpt, 'Meta (واتساپ) و SMS.ir (پیامک)' ), 'search/archive excerpt does not render the reviewed processors' );
$fail( dzn_theme_legal_public_provider_replace( $current ) === $current, 'unrelated public text must pass through unchanged' );

$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/platform/content/legal/privacy-policy.html' );
$fail( false === stripos( $source, 'telnyx' ), 'reviewed privacy source must not name the retired provider' );
$fail( false !== strpos( $source, 'Meta (واتساپ)' ), 'reviewed privacy source must name Meta for WhatsApp' );
$fail( false !== strpos( $source, 'SMS.ir (پیامک)' ), 'reviewed privacy source must name SMS.ir for SMS' );

echo "legal provider disclosure unit passed\n";
