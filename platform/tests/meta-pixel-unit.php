<?php
/**
 * Standalone Meta Pixel consent/configuration contract.
 *
 * Proves affirmative consent and default denial on the PHP side, that no executable Meta script or
 * noscript pixel image is emitted, that public configuration is limited to anonymous public pages,
 * and that local validation never claims provider delivery. The browser loader and one-shot Lead
 * behavior are covered by platform/tests/meta-pixel-consent-unit.js.
 */

$GLOBALS['dzn_meta_pixel_options'] = array();
$GLOBALS['dzn_meta_pixel_filters'] = array();
$GLOBALS['dzn_meta_pixel_admin'] = false;
$GLOBALS['dzn_meta_pixel_logged_in'] = false;
$GLOBALS['dzn_meta_pixel_home'] = 'https://delnavazan.com/';
$GLOBALS['dzn_meta_pixel_flags'] = array();

function get_option($key, $default = false) { return $GLOBALS['dzn_meta_pixel_options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['dzn_meta_pixel_options'][$key] = $value; return true; }
function delete_option($key) { unset($GLOBALS['dzn_meta_pixel_options'][$key]); return true; }
function add_action($name, $callback) {}
function apply_filters($tag, $value) { return $GLOBALS['dzn_meta_pixel_filters'][$tag] ?? $value; }
function home_url($path = '/') { return rtrim($GLOBALS['dzn_meta_pixel_home'], '/') . '/' . ltrim((string) $path, '/'); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function is_admin() { return (bool) $GLOBALS['dzn_meta_pixel_admin']; }
function is_user_logged_in() { return (bool) $GLOBALS['dzn_meta_pixel_logged_in']; }
function wp_doing_ajax() { return !empty($GLOBALS['dzn_meta_pixel_flags']['ajax']); }
function wp_doing_cron() { return !empty($GLOBALS['dzn_meta_pixel_flags']['cron']); }
function wp_is_json_request() { return !empty($GLOBALS['dzn_meta_pixel_flags']['json']); }
function is_feed() { return !empty($GLOBALS['dzn_meta_pixel_flags']['feed']); }
function is_preview() { return !empty($GLOBALS['dzn_meta_pixel_flags']['preview']); }
function is_customize_preview() { return !empty($GLOBALS['dzn_meta_pixel_flags']['customize']); }
function is_robots() { return !empty($GLOBALS['dzn_meta_pixel_flags']['robots']); }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_js($value) { return addslashes((string) $value); }
function esc_url($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function is_email($value) { return filter_var((string) $value, FILTER_VALIDATE_EMAIL) !== false; }
function wp_generate_uuid4() { return '00000000-0000-4000-8000-000000000000'; }
function current_time($type, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
function __($text, $domain = null) { return $text; }

require_once __DIR__ . '/../src/Core/Application/IntegrationSettingsService.php';
require_once __DIR__ . '/../src/Integrations/MetaPixel.php';

use Delnavazan\Platform\Integrations\MetaPixel;

function dzn_meta_pixel_configure(string $pixel, string $enabled): void {
    $GLOBALS['dzn_meta_pixel_options']['dzn_integration_settings_v1'] = array(
        'meta_pixel' => array('pixel_id' => $pixel, 'enabled' => $enabled),
    );
}

function dzn_meta_pixel_reset_request(): void {
    $GLOBALS['dzn_meta_pixel_admin'] = false;
    $GLOBALS['dzn_meta_pixel_logged_in'] = false;
    $GLOBALS['dzn_meta_pixel_home'] = 'https://delnavazan.com/';
    $GLOBALS['dzn_meta_pixel_filters'] = array();
    $GLOBALS['dzn_meta_pixel_flags'] = array();
    unset($_COOKIE[MetaPixel::CONSENT_COOKIE]);
}

function dzn_meta_pixel_assert($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function dzn_meta_pixel_config(): string {
    ob_start();
    MetaPixel::renderConfig();
    return (string) ob_get_clean();
}

function dzn_meta_pixel_assert_no_tracking(string $html, string $label): void {
    dzn_meta_pixel_assert(!str_contains($html, 'fbevents'), $label . ': must not emit fbevents');
    dzn_meta_pixel_assert(!str_contains($html, "fbq('init'"), $label . ': must not emit init');
    dzn_meta_pixel_assert(!str_contains($html, "fbq('track'"), $label . ': must not emit track');
    dzn_meta_pixel_assert(!str_contains($html, 'facebook.com/tr'), $label . ': must not emit noscript image');
    dzn_meta_pixel_assert(!str_contains($html, '<script'), $label . ': must not emit a script element');
}

// Disabled is inert even with a valid id.
dzn_meta_pixel_reset_request();
dzn_meta_pixel_configure('123456789012345', '0');
dzn_meta_pixel_assert(!MetaPixel::configured(), 'disabled pixel must not be configured');
dzn_meta_pixel_assert(!MetaPixel::publicContextEligible(), 'disabled pixel must not be eligible');
dzn_meta_pixel_assert(dzn_meta_pixel_config() === '', 'disabled pixel must print nothing');

// A malformed id is refused, never echoed.
dzn_meta_pixel_configure('not-a-pixel', '1');
dzn_meta_pixel_assert(MetaPixel::pixelId() === '', 'malformed pixel id must be rejected');
dzn_meta_pixel_assert(!MetaPixel::configured(), 'malformed pixel id must not be configured');
dzn_meta_pixel_assert(dzn_meta_pixel_config() === '', 'malformed pixel id must print nothing');

// Enabled public anonymous request: config meta only, default denial, never any Meta tracking code.
dzn_meta_pixel_configure('123456789012345', '1');
dzn_meta_pixel_reset_request();
dzn_meta_pixel_assert(MetaPixel::configured(), 'enabled valid pixel is configured');
dzn_meta_pixel_assert(MetaPixel::publicContextEligible(), 'public anonymous request should be eligible');
dzn_meta_pixel_assert(MetaPixel::consentState() === 'unset', 'missing cookie is unset/default deny');
dzn_meta_pixel_assert(!MetaPixel::consentGranted(), 'missing cookie must not grant consent');
$html = dzn_meta_pixel_config();
dzn_meta_pixel_assert(str_contains($html, '<meta name="dzn-meta-pixel-id" content="123456789012345">'), 'public config meta tag');
dzn_meta_pixel_assert_no_tracking($html, 'unconsented config');

// Affirmative consent only: accept exact accepted cookie; all other/legacy opt-out values are denied.
foreach (array('denied', 'false', '0', 'no', 'granted', '', 'accepted-maybe') as $value) {
    dzn_meta_pixel_reset_request();
    $_COOKIE[MetaPixel::CONSENT_COOKIE] = $value;
    dzn_meta_pixel_assert(!MetaPixel::consentGranted(), 'cookie value must not grant consent: ' . $value);
    dzn_meta_pixel_assert_no_tracking(dzn_meta_pixel_config(), 'non-consented config ' . $value);
}
dzn_meta_pixel_reset_request();
$_COOKIE[MetaPixel::CONSENT_COOKIE] = ' ACCEPTED ';
dzn_meta_pixel_assert(MetaPixel::consentState() === 'accepted', 'accepted cookie normalized');
dzn_meta_pixel_assert(MetaPixel::consentGranted(), 'accepted cookie grants consent');

// The filter can veto an accepted cookie but cannot grant consent without it.
$GLOBALS['dzn_meta_pixel_filters']['dzn_meta_pixel_consent_granted'] = false;
dzn_meta_pixel_assert(!MetaPixel::consentGranted(), 'consent filter veto');
dzn_meta_pixel_reset_request();
$GLOBALS['dzn_meta_pixel_filters']['dzn_meta_pixel_consent_granted'] = true;
dzn_meta_pixel_assert(!MetaPixel::consentGranted(), 'filter true must not manufacture consent');

// Enabling with accepted consent still never emits tracking code from PHP on its own.
$_COOKIE[MetaPixel::CONSENT_COOKIE] = 'accepted';
$html = dzn_meta_pixel_config();
dzn_meta_pixel_assert(str_contains($html, 'dzn-meta-pixel-id'), 'accepted request keeps config meta only');
dzn_meta_pixel_assert_no_tracking($html, 'accepted config');

// Off the public host, in admin/contexts, and for signed-in users the configuration is silent.
$blocked = array(
    'non-public host' => function () { $GLOBALS['dzn_meta_pixel_home'] = 'https://staging.example.com/'; },
    'admin' => function () { $GLOBALS['dzn_meta_pixel_admin'] = true; },
    'signed-in user' => function () { $GLOBALS['dzn_meta_pixel_logged_in'] = true; },
    'ajax' => function () { $GLOBALS['dzn_meta_pixel_flags']['ajax'] = true; },
    'cron' => function () { $GLOBALS['dzn_meta_pixel_flags']['cron'] = true; },
    'json' => function () { $GLOBALS['dzn_meta_pixel_flags']['json'] = true; },
    'feed' => function () { $GLOBALS['dzn_meta_pixel_flags']['feed'] = true; },
    'preview' => function () { $GLOBALS['dzn_meta_pixel_flags']['preview'] = true; },
    'customize' => function () { $GLOBALS['dzn_meta_pixel_flags']['customize'] = true; },
    'robots' => function () { $GLOBALS['dzn_meta_pixel_flags']['robots'] = true; },
);
foreach ($blocked as $label => $mutate) {
    dzn_meta_pixel_reset_request();
    $mutate();
    dzn_meta_pixel_assert(!MetaPixel::publicContextEligible(), $label . ' must not be eligible');
    dzn_meta_pixel_assert(dzn_meta_pixel_config() === '', $label . ' must not print config');
}

// Filters can veto public config or override public hosts.
dzn_meta_pixel_reset_request();
$GLOBALS['dzn_meta_pixel_filters']['dzn_meta_pixel_should_render'] = false;
dzn_meta_pixel_assert(!MetaPixel::publicContextEligible(), 'render filter veto');
dzn_meta_pixel_reset_request();
$GLOBALS['dzn_meta_pixel_home'] = 'https://staging.example.com/';
$GLOBALS['dzn_meta_pixel_filters']['dzn_meta_pixel_public_hosts'] = array('staging.example.com');
dzn_meta_pixel_assert(MetaPixel::publicContextEligible(), 'public host filter override');

// Local validation and secret-free status.
dzn_meta_pixel_reset_request();
dzn_meta_pixel_configure('123456789012345', '1');
$validation = MetaPixel::validateConfiguration();
dzn_meta_pixel_assert($validation['state'] === 'success' && $validation['code'] === 'configuration_valid', 'valid configuration');
dzn_meta_pixel_configure('', '1');
dzn_meta_pixel_assert(MetaPixel::validateConfiguration()['code'] === 'pixel_id_missing', 'missing pixel id');
dzn_meta_pixel_configure('123456789012345', '0');
dzn_meta_pixel_assert(MetaPixel::validateConfiguration()['state'] === 'blocked', 'disabled pixel is blocked');
$status = MetaPixel::status();
dzn_meta_pixel_assert($status['consent_mode'] === 'affirmative_required', 'status consent mode');
dzn_meta_pixel_assert($status['consent_cookie'] === 'dzn_marketing_consent', 'status consent cookie');

echo "Meta Pixel unit: PASS\n";
