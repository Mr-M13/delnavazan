<?php
namespace Delnavazan\Platform\Pwa;

use Delnavazan\Platform\Core\Support\BrandIdentity;
use Delnavazan\Platform\Core\Support\SeasonalBranding;

/**
 * Administrator-editable identity for the installable app shell.
 *
 * The manifest, the document head and the Apple touch icon all read this one
 * record, so the browser install and the public page cannot disagree. Custom
 * icons are generated into the uploads directory; the bundled icons remain the
 * fallback until an administrator uploads a logo.
 */
final class PwaSettings {
    public const OPTION = 'dzn_pwa_settings';
    public const ICON_DIRECTORY = 'dzn-pwa';
    public const DEFAULT_THEME_COLOR = '#104A4D';
    public const DEFAULT_BACKGROUND_COLOR = '#FBF8F2';
    public const ICON_FILES = array(
        'icon-192.png',
        'icon-512.png',
        'icon-maskable-512.png',
        'apple-touch-icon.png',
    );
    public const SEASONAL_ICON_FILES = array(
        'icon-192.png' => 'icon-192-christmas.png',
        'icon-512.png' => 'icon-512-christmas.png',
        'icon-maskable-512.png' => 'icon-maskable-512-christmas.png',
        'apple-touch-icon.png' => 'apple-touch-icon-christmas.png',
    );

    /**
     * @return array{name:string,short_name:string,description:string,theme_color:string,background_color:string,logo_attachment_id:int,updated_at:int,icons_updated_at:int}
     */
    public static function defaults(): array {
        $name = class_exists(BrandIdentity::class) ? (string) BrandIdentity::PERSIAN_NAME : 'دلنوازان';
        $description = class_exists(BrandIdentity::class) ? (string) BrandIdentity::TAGLINE : 'موسیقی ایرانی؛ برای ایرانیان دور از وطن';

        return array(
            'name' => $name,
            'short_name' => $name,
            'description' => $description,
            'theme_color' => self::DEFAULT_THEME_COLOR,
            'background_color' => self::DEFAULT_BACKGROUND_COLOR,
            'logo_attachment_id' => 0,
            'updated_at' => 0,
            'icons_updated_at' => 0,
        );
    }

    /**
     * @return array{name:string,short_name:string,description:string,theme_color:string,background_color:string,logo_attachment_id:int,updated_at:int,icons_updated_at:int}
     */
    public static function all(): array {
        $stored = function_exists('get_option') ? get_option(self::OPTION, array()) : array();
        if (!is_array($stored)) {
            $stored = array();
        }
        $defaults = self::defaults();
        $settings = array_merge($defaults, $stored);

        $settings['name'] = self::sanitizeText(self::scalarValue($settings['name']), 60, $defaults['name']);
        $settings['short_name'] = self::sanitizeText(self::scalarValue($settings['short_name']), 30, $settings['name']);
        $settings['description'] = self::sanitizeText(self::scalarValue($settings['description']), 300, $defaults['description']);
        $settings['theme_color'] = self::sanitizeColor(self::scalarValue($settings['theme_color']), self::DEFAULT_THEME_COLOR);
        $settings['background_color'] = self::sanitizeColor(self::scalarValue($settings['background_color']), self::DEFAULT_BACKGROUND_COLOR);
        $settings['logo_attachment_id'] = max(0, (int) self::scalarValue($settings['logo_attachment_id']));
        $settings['updated_at'] = max(0, (int) self::scalarValue($settings['updated_at']));
        $settings['icons_updated_at'] = max(0, (int) self::scalarValue($settings['icons_updated_at']));

        return $settings;
    }

    public static function name(): string {
        return self::all()['name'];
    }

    public static function shortName(): string {
        return self::all()['short_name'];
    }

    public static function description(): string {
        return self::all()['description'];
    }

    public static function themeColor(): string {
        return self::all()['theme_color'];
    }

    public static function backgroundColor(): string {
        return self::all()['background_color'];
    }

    /**
     * Rotate the worker URL and the shell cache whenever identity or icons
     * change, even when two saves happen in the same second.
     */
    public static function version(): string {
        $settings = self::all();
        return (string) $settings['updated_at'] . '-' . (string) $settings['icons_updated_at'];
    }

    public static function hasCustomIcons(): bool {
        $settings = self::all();
        if ($settings['icons_updated_at'] <= 0) {
            return false;
        }
        foreach (self::ICON_FILES as $file) {
            if (!is_readable(self::iconPath($file))) {
                return false;
            }
        }
        return true;
    }

    public static function iconUrl(string $file, ?int $timestamp = null): string {
        $file = basename($file);
        if (!in_array($file, self::ICON_FILES, true)) {
            return '';
        }
        if (self::seasonalBrandingActive($timestamp)) {
            $seasonal = self::SEASONAL_ICON_FILES[$file] ?? '';
            if ('' !== $seasonal) {
                $seasonalUrl = self::seasonalIconUrl($seasonal);
                if ('' !== $seasonalUrl) {
                    return $seasonalUrl;
                }
            }
        }
        if (self::hasCustomIcons()) {
            $directory = self::iconDirectory();
            if ('' !== $directory['url']) {
                return rtrim($directory['url'], '/') . '/' . $file . '?ver=' . rawurlencode(self::version());
            }
        }
        return self::bundledIconUrl($file);
    }

    public static function iconPath(string $file): string {
        $file = basename($file);
        if (!in_array($file, self::ICON_FILES, true)) {
            return '';
        }
        $directory = self::iconDirectory();
        return '' === $directory['path'] ? '' : rtrim($directory['path'], '/') . '/' . $file;
    }

    /**
     * @return array{path:string,url:string}
     */
    public static function iconDirectory(): array {
        if (!function_exists('wp_upload_dir')) {
            return array('path' => '', 'url' => '');
        }
        $uploads = wp_upload_dir();
        if (!is_array($uploads) || !empty($uploads['error']) || empty($uploads['basedir']) || empty($uploads['baseurl'])) {
            return array('path' => '', 'url' => '');
        }
        return array(
            'path' => rtrim((string) $uploads['basedir'], '/') . '/' . self::ICON_DIRECTORY,
            'url' => rtrim((string) $uploads['baseurl'], '/') . '/' . self::ICON_DIRECTORY,
        );
    }

    /**
     * Persist an already validated settings array. The caller owns upload and
     * icon generation so a failed image never replaces a working icon set.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function save(array $input): array {
        $current = self::all();
        $name = self::sanitizeText((string) ($input['name'] ?? $current['name']), 60, (string) self::defaults()['name']);
        $updated = time();
        if ($updated <= $current['updated_at']) {
            $updated = $current['updated_at'] + 1;
        }
        $next = array(
            'name' => $name,
            'short_name' => self::sanitizeText((string) ($input['short_name'] ?? $current['short_name']), 30, $name),
            'description' => self::sanitizeText((string) ($input['description'] ?? $current['description']), 300, (string) self::defaults()['description']),
            'theme_color' => self::sanitizeColor((string) ($input['theme_color'] ?? $current['theme_color']), self::DEFAULT_THEME_COLOR),
            'background_color' => self::sanitizeColor((string) ($input['background_color'] ?? $current['background_color']), self::DEFAULT_BACKGROUND_COLOR),
            'logo_attachment_id' => max(0, (int) ($input['logo_attachment_id'] ?? $current['logo_attachment_id'])),
            'updated_at' => $updated,
            'icons_updated_at' => max(0, (int) ($input['icons_updated_at'] ?? $current['icons_updated_at'])),
        );
        if (function_exists('update_option')) {
            update_option(self::OPTION, $next, false);
        }
        return $next;
    }

    public static function reset(): void {
        if (function_exists('delete_option')) {
            delete_option(self::OPTION);
        }
    }

    public static function sanitizeColor(string $value, string $fallback): string {
        $value = trim($value);
        return 1 === preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtoupper($value) : $fallback;
    }

    /**
     * @param mixed $value
     */
    private static function scalarValue($value): string {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function sanitizeText(string $value, int $limit, string $fallback): string {
        $value = function_exists('sanitize_text_field') ? (string) sanitize_text_field($value) : trim(strip_tags($value));
        $value = trim($value);
        if ('' === $value) {
            $value = $fallback;
        }
        if (function_exists('mb_substr')) {
            $value = mb_substr($value, 0, $limit);
        } else {
            $value = substr($value, 0, $limit);
        }
        return $value;
    }

    private static function bundledIconUrl(string $file): string {
        $file = basename($file);
        $allowed = array_merge(self::ICON_FILES, array_values(self::SEASONAL_ICON_FILES));
        if (!in_array($file, $allowed, true)) {
            return '';
        }
        $plugin = defined('DZN_PLATFORM_FILE') ? DZN_PLATFORM_FILE : dirname(__DIR__, 2) . '/delnavazan-platform.php';
        return plugins_url('assets/pwa/' . $file, $plugin);
    }

    /**
     * Seasonal icons ride the bundled asset path and carry their own filemtime,
     * so next season's replacement is not served from a year-old browser cache.
     */
    private static function seasonalIconUrl(string $file): string {
        $path = dirname(__DIR__, 2) . '/assets/pwa/' . basename($file);
        if (!is_readable($path)) {
            return '';
        }
        $url = self::bundledIconUrl($file);
        $modified = (int) filemtime($path);
        return $modified > 0 ? $url . '?ver=' . $modified : $url;
    }

    /**
     * The public surface only switches inside WordPress. Outside it — and in
     * the PWA unit harness — the everyday icons stay in force.
     */
    private static function seasonalBrandingActive(?int $timestamp = null): bool {
        if (!function_exists('wp_timezone')) {
            return false;
        }
        return class_exists(SeasonalBranding::class) && SeasonalBranding::isActive($timestamp);
    }
}
