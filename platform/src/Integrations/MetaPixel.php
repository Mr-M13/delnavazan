<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;

/**
 * Meta (Facebook & Instagram) Pixel for the public marketing site.
 *
 * Browser-side only. The plugin emits public configuration and the theme's consent controller loads
 * Meta's script only after affirmative marketing consent (`dzn_marketing_consent=accepted`). An
 * absent, denied or unknown cookie never loads the loader, never creates advertising cookies and
 * never fires an event. The helper permits only the single `Lead` event after an authoritative
 * successful introductory booking response, keyed and deduplicated by booking reference.
 *
 * It never performs advanced matching and never sends a name, email, phone number or any other
 * personal data. Signed-in users, administration requests, feeds, previews and non-public hosts
 * never receive the pixel configuration. Server-side Conversions API delivery is deliberately not
 * part of this integration.
 */
final class MetaPixel {
    public const PROVIDER = 'meta_pixel';
    public const RESULT_OPTION = 'dzn_meta_pixel_connection_result';
    public const CONSENT_COOKIE = 'dzn_marketing_consent';
    public const CONSENT_ACCEPTED = 'accepted';
    public const CONSENT_DENIED = 'denied';
    private const PIXEL_PATTERN = '/^[0-9]{5,20}$/D';

    /** Hosts that serve the public marketing site. Never track a staging or local host. */
    private const PUBLIC_HOSTS = array('delnavazan.com', 'www.delnavazan.com');

    public static function register(): void {
        add_action('wp_head', array(__CLASS__, 'renderConfig'), 5);
    }

    /** Validated, stored pixel id. Empty when unset or malformed. */
    public static function pixelId(): string {
        $value = self::setting('pixel_id');
        return preg_match(self::PIXEL_PATTERN, $value) === 1 ? $value : '';
    }

    public static function enabled(): bool {
        return self::setting('enabled') === '1';
    }

    public static function configured(): bool {
        return self::enabled() && self::pixelId() !== '';
    }

    /**
     * Whether this request may expose public pixel configuration to the consent controller.
     *
     * This never prints Meta's loader, never sets a cookie and never fires an event. Consent is
     * checked by the client-side controller before any Meta asset or event is created. The server
     * only emits the public pixel id meta tag on eligible anonymous public pages.
     */
    public static function publicContextEligible(): bool {
        if (!self::configured()) return false;
        if (is_admin()) return false;
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) return false;
        if (function_exists('wp_doing_cron') && wp_doing_cron()) return false;
        if (function_exists('wp_is_json_request') && wp_is_json_request()) return false;
        if (function_exists('is_feed') && is_feed()) return false;
        if (function_exists('is_preview') && is_preview()) return false;
        if (function_exists('is_customize_preview') && is_customize_preview()) return false;
        if (function_exists('is_robots') && is_robots()) return false;
        // Portal and account pages belong to signed-in people; never advertise to them.
        if (is_user_logged_in()) return false;
        if (!self::isPublicHost()) return false;
        return (bool) apply_filters('dzn_meta_pixel_should_render', true);
    }

    /** Emit public pixel configuration for the consent controller; never emits Meta's script. */
    public static function renderConfig(): void {
        if (!self::publicContextEligible()) return;
        $pixel = self::pixelId();
        if ($pixel === '') return;
        echo '<meta name="dzn-meta-pixel-id" content="' . esc_attr($pixel) . '">' . "\n";
    }

    /** Current stored marketing consent: accepted, denied or unset. */
    public static function consentState(): string {
        $cookie = isset($_COOKIE[self::CONSENT_COOKIE]) ? strtolower(trim((string) $_COOKIE[self::CONSENT_COOKIE])) : '';
        if ($cookie === self::CONSENT_ACCEPTED) return self::CONSENT_ACCEPTED;
        if ($cookie === self::CONSENT_DENIED) return self::CONSENT_DENIED;
        return 'unset';
    }

    /**
     * Affirmative consent is required; the filter can only veto an already-accepted cookie.
     *
     * Default denial applies when the cookie is absent, unknown or denied. A filter returning true
     * cannot manufacture consent without the explicit accepted cookie.
     */
    public static function consentGranted(): bool {
        if (self::consentState() !== self::CONSENT_ACCEPTED) return false;
        return (bool) apply_filters('dzn_meta_pixel_consent_granted', true);
    }

    /** Local-only validation. It never contacts Meta, so it proves configuration, not delivery. */
    public static function validateConfiguration(): array {
        if (self::pixelId() === '') {
            return array('state' => 'failed', 'code' => self::setting('pixel_id') === '' ? 'pixel_id_missing' : 'pixel_id_invalid');
        }
        if (!self::enabled()) return array('state' => 'blocked', 'code' => 'disabled');
        return array('state' => 'success', 'code' => 'configuration_valid');
    }

    /** Secret-free status for the integrations control plane. */
    public static function status(): array {
        $last = (array) get_option(self::RESULT_OPTION, array());
        return array(
            'enabled' => self::enabled(),
            'pixel_id_present' => self::pixelId() !== '',
            'browser_pixel' => self::configured() ? 'configured' : 'not_configured',
            'consent_mode' => 'affirmative_required',
            'consent_cookie' => self::CONSENT_COOKIE,
            'public_hosts' => self::publicHosts(),
            'last_validation' => array(
                'state' => (string) ($last['state'] ?? 'not_run'),
                'code' => (string) ($last['code'] ?? ''),
                'at' => (string) ($last['at'] ?? ''),
            ),
        );
    }

    private static function isPublicHost(): bool {
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        if ($host === '') return false;
        return in_array($host, self::publicHosts(), true);
    }

    /** @return string[] */
    private static function publicHosts(): array {
        $hosts = (array) apply_filters('dzn_meta_pixel_public_hosts', self::PUBLIC_HOSTS);
        return array_values(array_filter(array_map(static fn($host): string => strtolower(trim((string) $host)), $hosts)));
    }

    private static function setting(string $field): string {
        try {
            return trim((new IntegrationSettingsService())->value(self::PROVIDER, $field));
        } catch (\Throwable) {
            return '';
        }
    }
}
