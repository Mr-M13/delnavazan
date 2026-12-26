<?php
/**
 * Source contract for the Meta Pixel affirmative-consent corrective surface.
 *
 * Keeps server configuration inert, the consent UI accessible and functional without blocking
 * essential site behavior, the browser loader fail-closed, and the legal drafts truthful about
 * optional Meta Pixel use. It does not replace the PHP/JS unit execution tests or live browser
 * verification.
 */
$root = dirname(__DIR__, 2);
$fail = array();
$read = static function (string $relative) use ($root): string {
    $path = $root . '/' . $relative;
    return is_readable($path) ? (string) file_get_contents($path) : '';
};
$assert = static function (bool $condition, string $message) use (&$fail): void {
    if (!$condition) $fail[] = $message;
};

$pixel = $read('platform/src/Integrations/MetaPixel.php');
$assert($pixel !== '', 'MetaPixel.php missing');
$assert(str_contains($pixel, "CONSENT_COOKIE = 'dzn_marketing_consent'"), 'consent cookie constant');
$assert(str_contains($pixel, "CONSENT_ACCEPTED = 'accepted'"), 'accepted value constant');
$assert(str_contains($pixel, 'public static function consentGranted(): bool'), 'consentGranted method');
$assert(str_contains($pixel, "self::consentState() !== self::CONSENT_ACCEPTED"), 'affirmative consent gate');
$assert(str_contains($pixel, 'dzn_meta_pixel_consent_granted'), 'filter veto preserved');
$assert(!str_contains($pixel, 'renderBaseCode'), 'legacy base-code renderer removed');
$assert(!str_contains($pixel, 'fbevents.js'), 'PHP must not emit fbevents loader');
$assert(!str_contains($pixel, "fbq('init'"), 'PHP must not emit fbq init');
$assert(!str_contains($pixel, "fbq('track'"), 'PHP must not emit fbq track');
$assert(!str_contains($pixel, 'facebook.com/tr'), 'PHP must not emit noscript pixel image');
$assert(str_contains($pixel, "apply_filters('dzn_meta_pixel_consent_granted', true)"), 'filter veto direction');
$assert(str_contains($pixel, "consent_mode' => 'affirmative_required'"), 'status reports affirmative mode');

$consent = $read('theme/inc/consent.php');
$assert($consent !== '', 'theme/inc/consent.php missing');
$assert(str_contains($consent, "wp_enqueue_script(\n\t\t'delnavazan-consent'") || str_contains($consent, "delnavazan-consent"), 'consent script enqueue');
$assert(str_contains($consent, 'dznConsentConfig'), 'consent config localized');
$assert(str_contains($consent, 'dzn_theme_consent_ui'), 'consent UI renderer');
$assert(str_contains($consent, 'dzn_theme_consent_settings_button'), 'persistent settings control');
$assert(str_contains($consent, '<dialog'), 'native accessible dialog');
$assert(str_contains($consent, 'aria-labelledby="dzn-consent-dialog-title"'), 'dialog labelling');
$assert(str_contains($consent, 'aria-live="polite"'), 'state live region');
$assert(str_contains($consent, 'data-dzn-consent-choice="accepted"'), 'Accept control');
$assert(str_contains($consent, 'data-dzn-consent-choice="denied"'), 'Reject control');
$assert(str_contains($consent, 'data-dzn-consent-open'), 'Cookie Settings control');
$assert(str_contains($consent, 'data-dzn-consent-withdraw'), 'Withdraw control');
$assert(str_contains($consent, "Accept</span>") && str_contains($consent, "Reject</span>") && str_contains($consent, "Withdraw consent</span>"), 'bilingual button labels');
$assert(str_contains($consent, "home_url( '/privacy-policy/' )"), 'privacy policy link');
$assert(str_contains($consent, "home_url( '/cookie-policy/' )"), 'cookie policy link');
$assert(str_contains($consent, 'آیا با استفاده از کوکی‌های اختیاری موافقید؟'), 'compact notice copy');
$assert(str_contains($consent, 'facebookScriptUrl'), 'theme localizes the Meta loader URL for the gated client controller');
$assert(!str_contains($consent, "fbq('init'") && !str_contains($consent, "fbq('track'"), 'theme markup must not emit Meta events');

$functions = $read('theme/functions.php');
$assert(str_contains($functions, "inc/consent.php"), 'theme functions requires consent module');
$footer = $read('theme/footer.php');
$assert(str_contains($footer, 'dzn_theme_consent_ui()'), 'footer renders consent UI');
$legal = $read('theme/inc/legal.php');
$assert(str_contains($legal, 'dzn_theme_consent_settings_button'), 'footer policy links include settings control');

$js = $read('theme/assets/js/consent.js');
$assert($js !== '', 'consent.js missing');
$assert(str_contains($js, 'dzn_marketing_consent'), 'consent cookie name');
$assert(str_contains($js, "raw === 'accepted'"), 'exact accepted cookie read');
$assert(str_contains($js, 'connect.facebook.net/en_US/fbevents.js'), 'Meta loader URL only after consent');
$assert(str_contains($js, 'if (!allowed() || loadAttempted) return false;'), 'loader consent guard');
$assert(str_contains($js, "fbq('init', pixelId)"), 'init only inside loader');
$assert(str_contains($js, "fbq('track', 'PageView')"), 'PageView only inside loader');
$assert(str_contains($js, 'trackLead'), 'one-shot Lead helper');
$assert(str_contains($js, 'REFERENCE_PATTERN'), 'authoritative reference validation');
$assert(str_contains($js, 'sentLeads.has(eventId)'), 'one-shot duplicate prevention');
$assert(str_contains($js, 'content_name: \'intro_booking_request\''), 'fixed Lead content_name');
$assert(str_contains($js, "deleteCookie('_fbp')") && str_contains($js, "deleteCookie('_fbc')"), 'advertising cookie cleanup');
$assert(str_contains($js, 'neutralizeFbq'), 'withdrawal suppresses loaded fbq');
$assert(str_contains($js, "active.callMethod.call(active, 'consent', 'revoke')"), 'withdrawal tells an executed Meta provider to revoke consent');
$assert(str_contains($js, 'Object.freeze(noop)') && str_contains($js, 'Object.defineProperty(window, name'), 'withdrawal locks the neutralized fbq global so a late provider cannot re-attach');
$assert(str_contains($js, 'const removePixelScript') && str_contains($js, 'removePixelScript();'), 'withdrawal removes the injected provider loader');
$assert(str_contains($js, 'new window.BroadcastChannel') && str_contains($js, "addEventListener('storage'") && str_contains($js, 'handleSyncMessage'), 'withdrawal propagates to other open documents with a storage fallback');
$assert(!str_contains($js, "fbq('track', 'Purchase'"), 'no Purchase event');
$assert(!str_contains($js, "fbq('track', 'Schedule'"), 'no Schedule event');
$assert(str_contains($js, 'window.location.reload'), 're-accept after withdrawal reloads cleanly');
$assert(str_contains($js, 'applyConsent') && str_contains($js, 'openSettings'), 'explicit controls');

$booking = $read('theme/assets/js/booking.js');
$assert(str_contains($booking, 'window.dznMetaPixel.trackLead(result.request_reference)'), 'booking uses one-shot trackLead');
$assert(!str_contains($booking, 'window.dznMetaPixel.track('), 'booking no longer uses generic track');
$assert(!str_contains($booking, 'fbq('), 'booking does not call fbq directly');
$guardPos = strpos($booking, "if (!response.ok || !result.success || !result.request_reference)");
$leadPos = strpos($booking, 'window.dznMetaPixel.trackLead(result.request_reference)');
$assert($guardPos !== false && $leadPos !== false && $leadPos > $guardPos, 'Lead call follows authoritative success guard');
$assert(str_contains($booking, 'Consent or tracking failures must never interfere with the booking confirmation.'), 'tracking failure isolated from booking flow');

$controller = $read('platform/src/Admin/Controller/IntegrationControlPlaneController.php');
$assert(str_contains($controller, 'affirmative consent, default denial'), 'admin describes affirmative consent');
$assert(str_contains($controller, 'dzn_marketing_consent=accepted'), 'admin names accepted cookie');
$assert(str_contains($controller, 'duplicate calls for the same reference are ignored'), 'admin describes duplicate prevention');
$assert(!str_contains($controller, 'A consent manager can deny marketing cookies by setting'), 'removed opt-out-only warning');

$privacy = $read('platform/content/legal/privacy-policy.html');
$cookie = $read('platform/content/legal/cookie-policy.html');
$assert(str_starts_with(ltrim($privacy), '<!--'), 'privacy draft remains source draft');
$assert(str_starts_with(ltrim($cookie), '<!--'), 'cookie draft remains source draft');
$assert(str_contains($privacy, 'DRAFT') && str_contains($privacy, '1.2-draft-2026-12-23'), 'privacy draft version');
$assert(str_contains($cookie, 'DRAFT') && str_contains($cookie, '1.2-draft-2026-12-23'), 'cookie draft version');
$assert(str_contains($privacy, 'Meta Pixel') && str_contains($privacy, 'dzn_marketing_consent=accepted'), 'privacy describes consent gate');
$assert(str_contains($privacy, '_fbp') && str_contains($privacy, '_fbc'), 'privacy describes Meta cookies');
$assert(str_contains($privacy, 'پس بگیرید'), 'privacy withdrawal');
$assert(str_contains($cookie, 'Meta Pixel') && str_contains($cookie, 'dzn_marketing_consent'), 'cookie policy consent cookie');
$assert(str_contains($cookie, 'پس گرفتن رضایت') && str_contains($cookie, '_fbp') && str_contains($cookie, '_fbc'), 'cookie policy withdrawal/cookies');
$assert(!str_contains($cookie, 'پلتفرم مدیریت رضایت کوکی یا دکمهٔ «رد همهٔ کوکی‌ها» در وب‌سایت وجود ندارد'), 'cookie policy no longer claims no consent controls');

$provisioner = $read('platform/src/Core/Application/LegalPageProvisioner.php');
$assert(substr_count($provisioner, "'version' => '1.2-draft-2026-12-23'") >= 2, 'provisioner privacy/cookie versions updated');
$themeLegal = $read('theme/inc/legal.php');
$assert(preg_match_all("/'document_version' => dzn_theme_legal_document_version\\( '(?:privacy-policy|cookie-policy)', '1\\.2-draft-2026-12-23' \\)/", $themeLegal) === 2, 'theme privacy/cookie versions updated through the shared legal version authority');

$docs = $read('docs/integrations/meta-pixel.md');
$assert(str_contains($docs, 'consent-first and default-deny'), 'docs describe default deny');
$assert(str_contains($docs, 'trackLead') && str_contains($docs, 'one-shot'), 'docs describe Lead guard');
$assert(str_contains($docs, 'Temporary disable'), 'docs cover temporary admin disable');
$assert(str_contains($docs, 'No server-side Conversions API implementation exists'), 'docs preserve no-CAPI boundary');
$assert(str_contains($docs, 'consent`) / `revoke') || str_contains($docs, '`consent`/`revoke`'), 'docs describe provider consent revoke on withdrawal');
$assert(str_contains($docs, 'BroadcastChannel') && str_contains($docs, 'storage-event fallback'), 'docs describe cross-document withdrawal propagation');
$assert(str_contains($docs, 'cannot be forcibly killed by page JavaScript') && str_contains($docs, 'best-effort browser'), 'docs state honest limits of stopping an already executing third-party provider');

// Render the theme consent controls with stubbed WordPress functions (no runtime WordPress).
if (!defined('ABSPATH')) define('ABSPATH', '/tmp/');
$GLOBALS['dzn_consent_enqueued'] = array();
$GLOBALS['dzn_consent_localized'] = array();
function add_action($name, $callback) {}
function wp_enqueue_style($handle, $src, $deps = array(), $ver = false) { $GLOBALS['dzn_consent_enqueued'][] = array('type' => 'style', 'handle' => $handle, 'src' => $src); }
function wp_enqueue_script($handle, $src, $deps = array(), $ver = false, $args = array()) { $GLOBALS['dzn_consent_enqueued'][] = array('type' => 'script', 'handle' => $handle, 'src' => $src, 'args' => $args); }
function wp_localize_script($handle, $name, $data) { $GLOBALS['dzn_consent_localized'][$handle][$name] = $data; }
class DznConsentThemeStub { public function get($key) { return '1.0'; } }
function wp_get_theme() { return new DznConsentThemeStub(); }
function get_theme_file_path($relative = '') { return dirname(__DIR__, 2) . '/theme/' . ltrim((string) $relative, '/'); }
function get_theme_file_uri($relative = '') { return 'https://delnavazan.com/wp-content/themes/delnavazan-theme/' . ltrim((string) $relative, '/'); }
function home_url($path = '/') { return 'https://delnavazan.com/' . ltrim((string) $path, '/'); }
function esc_html_e($text, $domain = null) { echo htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr_e($text, $domain = null) { echo htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function __($text, $domain = null) { return (string) $text; }
require_once $root . '/theme/inc/consent.php';
ob_start();
dzn_theme_consent_ui();
$markup = (string) ob_get_clean();
$assert(str_contains($markup, '<dialog id="dzn-consent-dialog"'), 'rendered dialog present');
$assert(str_contains($markup, 'data-dzn-consent-choice="accepted"') && str_contains($markup, 'data-dzn-consent-choice="denied"'), 'rendered Accept/Reject controls');
$assert(str_contains($markup, 'data-dzn-consent-withdraw') && str_contains($markup, 'data-dzn-consent-close'), 'rendered Withdraw/Close controls');
$assert(str_contains($markup, 'hidden'), 'banner/withdraw initially hidden for JS-controlled state');
$assert(!str_contains($markup, '<script'), 'rendered consent markup contains no script');
$assert(preg_match('/<aside\b[^>]*data-dzn-consent-banner[^>]*>(.*?)<\/aside>/s', $markup, $bannerMatch) === 1, 'rendered first-visit notice present');
$bannerMarkup = (string) ($bannerMatch[1] ?? '');
$assert(str_contains($bannerMarkup, 'آیا با استفاده از کوکی‌های اختیاری موافقید؟') && str_contains($bannerMarkup, 'پذیرفتن') && str_contains($bannerMarkup, 'رد کردن') && str_contains($bannerMarkup, 'تنظیمات'), 'compact notice contains only the approved prompt and three actions');
$assert(!str_contains($bannerMarkup, 'سیاست') && !str_contains($bannerMarkup, 'Meta Pixel') && !str_contains($bannerMarkup, 'lang="en"'), 'detailed information stays in settings dialog and policy page');
dzn_theme_consent_assets();
$handles = array_column($GLOBALS['dzn_consent_enqueued'], 'handle');
$assert(in_array('delnavazan-consent', $handles, true), 'consent assets enqueued');
$config = $GLOBALS['dzn_consent_localized']['delnavazan-consent']['dznConsentConfig'] ?? array();
$assert(($config['cookieName'] ?? '') === 'dzn_marketing_consent', 'localized consent cookie name');
$assert(($config['cookieMaxAge'] ?? 0) === 15552000, 'localized consent max age');
$assert(str_contains($config['facebookScriptUrl'] ?? '', 'connect.facebook.net/en_US/fbevents.js'), 'localized loader URL');
$css = $read('theme/assets/css/consent.css');
$assert(str_contains($css, 'inline-size: min(272px') && str_contains($css, 'body.home .dzn-consent'), 'compact bottom-left notice sizing and floating-control clearance');
$assert(str_contains($css, '.dzn-consent[hidden]') && str_contains($css, 'display: none !important'), 'hidden notice is fully removed from rendering');
$editorial = $read('theme/assets/css/editorial.css');
$assert(str_contains($editorial, '.dzn-document--policy .dzn-document__content .dzn-prose :where(ul,ol)'), 'policy pages share legal-document list typography and RTL spacing');
$assert(array_key_exists('unset', $config['strings'] ?? array()) && array_key_exists('accepted', $config['strings'] ?? array()) && array_key_exists('denied', $config['strings'] ?? array()), 'localized state strings');

if ($fail) {
    fwrite(STDERR, "Meta Pixel consent source contract failed:\n - " . implode("\n - ", $fail) . "\n");
    exit(1);
}
echo "Meta Pixel consent source contract passed\n";
