<?php
namespace Delnavazan\Platform\Pwa;

/**
 * Installable app-shell endpoints for the public site.
 *
 * The manifest and the service worker must be served from the site origin: a
 * service worker only controls the origin and path scope it is served from.
 * WordPress routes both resources here, and the worker caches only the public
 * shell. Authenticated, stateful and REST routes stay network-only.
 */
final class PwaShell {
    public const MANIFEST_PATH = '/manifest.webmanifest';
    public const SERVICE_WORKER_PATH = '/sw.js';
    public const THEME_COLOR = '#104A4D';
    public const BACKGROUND_COLOR = '#FBF8F2';
    public const CACHE_PREFIX = 'dzn-pwa-';

    public static function register(): void {
        add_action('template_redirect', array(self::class, 'serve'), 0);
    }

    /**
     * Serve exactly the two root-scoped app-shell resources. Every other
     * request continues through WordPress untouched.
     */
    public static function serve(): void {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ('GET' !== $method && 'HEAD' !== $method) {
            return;
        }
        $requestPath = self::pathOf((string) ($_SERVER['REQUEST_URI'] ?? ''));
        if (self::pathOf(self::manifestUrl()) === $requestPath) {
            self::sendManifest('HEAD' === $method);
            exit;
        }
        if (self::pathOf(self::serviceWorkerUrl()) === $requestPath) {
            self::sendServiceWorker('HEAD' === $method);
            exit;
        }
    }

    public static function manifestUrl(): string {
        return home_url(self::MANIFEST_PATH);
    }

    public static function serviceWorkerUrl(): string {
        return home_url(self::SERVICE_WORKER_PATH) . '?ver=' . rawurlencode(self::cacheVersion());
    }

    /**
     * The install scope is the site's home path, including a subdirectory
     * install. It is always returned with one trailing slash.
     */
    public static function homePath(): string {
        $path = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        return '' === $path ? '/' : '/' . $path . '/';
    }

    /**
     * The installed app opens the account dashboard. A signed-out visitor is
     * redirected to the login route by the dashboard authority, while a
     * signed-in visitor lands on their portal, so the app never parks on the
     * public marketing home.
     */
    public static function startPath(): string {
        return self::homePath() . 'dashboard/';
    }

    public static function startUrl(): string {
        return home_url('/dashboard/');
    }

    public static function assetUrl(string $file): string {
        return PwaSettings::iconUrl($file);
    }

    public static function appName(): string {
        return PwaSettings::name();
    }

    public static function appDescription(): string {
        return PwaSettings::description();
    }

    /**
     * The web app manifest. Icon URLs and the start URL stay same-origin so the
     * browser can install the shell it is already viewing.
     *
     * @return array<string,mixed>
     */
    public static function manifest(): array {
        return array(
            'id' => self::homePath(),
            'name' => PwaSettings::name(),
            'short_name' => PwaSettings::shortName(),
            'description' => PwaSettings::description(),
            'lang' => 'fa-IR',
            'dir' => 'rtl',
            'start_url' => self::startPath(),
            'scope' => self::homePath(),
            'display' => 'standalone',
            'background_color' => PwaSettings::backgroundColor(),
            'theme_color' => PwaSettings::themeColor(),
            'categories' => array('education', 'music'),
            'prefer_related_applications' => false,
            'icons' => array(
                array(
                    'src' => PwaSettings::iconUrl('icon-192.png'),
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ),
                array(
                    'src' => PwaSettings::iconUrl('icon-512.png'),
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ),
                array(
                    'src' => PwaSettings::iconUrl('icon-maskable-512.png'),
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'maskable',
                ),
            ),
        );
    }

    /**
     * Every install gets a fresh cache name when the plugin, its worker or the
     * public stylesheet changes, so a deploy cannot leave an old shell behind.
     * The filter exists for tests and for an emergency cache invalidation.
     */
    public static function cacheVersion(): string {
        $stamps = array(
            defined('DZN_PLATFORM_VERSION') ? (string) DZN_PLATFORM_VERSION : '0',
            defined('DZN_PLATFORM_BUILD_ID') ? (string) DZN_PLATFORM_BUILD_ID : '0',
            PwaSettings::version(),
        );
        foreach (array(self::pluginMainFile(), self::serviceWorkerTemplatePath()) as $file) {
            if (is_readable($file)) {
                $stamps[] = (string) filemtime($file);
            }
        }
        if (function_exists('get_theme_file_path')) {
            $stylesheet = (string) get_theme_file_path('assets/css/theme.css');
            if ('' !== $stylesheet && is_readable($stylesheet)) {
                $stamps[] = (string) filemtime($stylesheet);
            }
        }
        $version = substr(hash('sha256', implode('|', $stamps)), 0, 12);
        return (string) apply_filters('dzn_pwa_cache_version', $version);
    }

    public static function serviceWorkerSource(): string {
        $template = @file_get_contents(self::serviceWorkerTemplatePath());
        if (!is_string($template)) {
            return '';
        }
        return str_replace('__DZN_PWA_CACHE_VERSION__', self::cacheVersion(), $template);
    }

    private static function sendManifest(bool $headOnly): void {
        self::sendHeaders('application/manifest+json; charset=utf-8', 'no-cache, max-age=0, must-revalidate');
        if ($headOnly) {
            return;
        }
        echo (string) wp_json_encode(self::manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function sendServiceWorker(bool $headOnly): void {
        self::sendHeaders('text/javascript; charset=utf-8', 'no-cache, max-age=0, must-revalidate');
        if ($headOnly) {
            return;
        }
        echo self::serviceWorkerSource();
    }

    private static function sendHeaders(string $contentType, string $cacheControl): void {
        if (headers_sent()) {
            return;
        }
        status_header( 200 );
        header('Content-Type: ' . $contentType);
        header('Cache-Control: ' . $cacheControl);
        header('X-Content-Type-Options: nosniff');
    }

    private static function pathOf(string $url): string {
        $path = rtrim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        return '' === $path ? '/' : $path;
    }

    private static function pluginMainFile(): string {
        if (defined('DZN_PLATFORM_FILE')) {
            return (string) DZN_PLATFORM_FILE;
        }
        return dirname(__DIR__, 2) . '/delnavazan-platform.php';
    }

    private static function serviceWorkerTemplatePath(): string {
        $root = defined('DZN_PLATFORM_DIR') ? (string) DZN_PLATFORM_DIR : dirname(__DIR__, 2) . '/';
        return rtrim($root, '/') . '/assets/pwa/service-worker.js';
    }
}
