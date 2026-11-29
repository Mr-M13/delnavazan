<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Support\BrandIdentity;

/**
 * Public, single-purpose redirect for the WhatsApp template cancellation button.
 *
 * WhatsApp/Meta refused the direct wa.me deep link as a template button URL, so
 * the approved template points at this clean Delnavazan URL. The route carries
 * the reviewed WhatsApp destination and the pre-filled cancellation message; it
 * accepts no parameters and performs no state change.
 */
final class IntroCancellationRedirect {
    public const PATH = 'intro-cancel';

    public static function register(): void {
        add_action('template_redirect', array(self::class, 'handle'), 0);
    }

    public static function handle(): void {
        $path = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
        if ($path !== self::PATH) { return; }
        nocache_headers();
        // The destination is a fixed, reviewed BrandIdentity value, never request input.
        wp_redirect(esc_url_raw(BrandIdentity::introCancellationLink()), 302, 'Delnavazan');
        exit;
    }
}
