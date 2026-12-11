<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Pwa\PwaIconGenerator;
use Delnavazan\Platform\Pwa\PwaSettings;
use Delnavazan\Platform\Pwa\PwaShell;

/**
 * Settings → App: the administrator-owned install identity.
 *
 * Names, colours and the uploaded logo are the only values a browser uses to
 * install the shell. Uploads are validated and converted into the four fixed
 * PNG sizes; nothing from the browser becomes a path or an arbitrary URL.
 */
final class PwaSettingsController {
    public const MENU_SLUG = 'dzn-app';
    public const CAPABILITY = 'manage_options';
    public const SAVE_ACTION = 'dzn_pwa_settings_save';
    public const RESET_ACTION = 'dzn_pwa_settings_reset';

    public static function register(): void {
        add_action('admin_post_' . self::SAVE_ACTION, array(self::class, 'handleSave'));
        add_action('admin_post_' . self::RESET_ACTION, array(self::class, 'handleReset'));
    }

    public static function render(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('Forbidden', 403);
        }
        $settings = PwaSettings::all();
        $customIcons = PwaSettings::hasCustomIcons();
        $notice = self::notice();

        echo '<div class="wrap dzn-settings-page" dir="ltr">';
        echo '<h1>App</h1>';
        echo '<p class="dzn-settings-lede">The installable app uses this identity everywhere: the browser manifest, the document head and the home-screen icon. Changes are public as soon as they are saved.</p>';
        if ($notice !== []) {
            echo '<div class="notice notice-' . esc_attr($notice[0]) . ' is-dismissible"><p>' . esc_html($notice[1]) . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data">';
        wp_nonce_field(self::SAVE_ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SAVE_ACTION) . '">';

        echo '<section class="dzn-settings-card" id="app-identity">';
        echo '<h2>App identity</h2>';
        echo '<p class="dzn-settings-note">The name is shown under the icon on the home screen. The short name is used where the launcher has little space.</p>';
        echo '<table class="form-table dzn-settings-table" role="presentation"><tbody>';
        self::textRow('name', 'App name', $settings['name'], 60, true, 'For example: دلنوازان');
        self::textRow('short_name', 'Short name', $settings['short_name'], 30, true, 'Keep this short enough for a home-screen launcher.');
        echo '<tr><th scope="row"><label for="dzn-pwa-description">Description</label></th><td>';
        echo '<textarea id="dzn-pwa-description" name="description" rows="3" maxlength="300" class="large-text">' . esc_textarea($settings['description']) . '</textarea>';
        echo '<p class="description">A short description for install surfaces and supporting browsers.</p></td></tr>';
        echo '</tbody></table>';
        echo '</section>';

        echo '<section class="dzn-settings-card" id="app-colours">';
        echo '<h2>Install colours</h2>';
        echo '<p class="dzn-settings-note">The theme colour tints the browser chrome around the installed app. The background colour is used behind the splash screen and, for custom icons, behind the uploaded logo.</p>';
        echo '<table class="form-table dzn-settings-table" role="presentation"><tbody>';
        self::colorRow('theme_color', 'Theme colour', $settings['theme_color']);
        self::colorRow('background_color', 'Background colour', $settings['background_color']);
        echo '</tbody></table>';
        echo '</section>';

        echo '<section class="dzn-settings-card" id="app-icon">';
        echo '<h2>App icon</h2>';
        echo '<p class="dzn-settings-note">Upload one logo and the platform generates the 192px, 512px, maskable 512px and Apple 180px PNGs. A square image with transparent or plain edges works best. The source is kept in the Media Library.</p>';
        echo '<p><strong>Current source:</strong> <span class="dzn-status-badge">' . esc_html($customIcons ? 'Custom uploaded logo' : 'Bundled Delnavazan logo') . '</span></p>';
        echo '<div class="dzn-pwa-settings__icons">';
        foreach (array(
            'icon-192.png' => '192 × 192',
            'icon-512.png' => '512 × 512',
            'icon-maskable-512.png' => '512 × 512 maskable',
            'apple-touch-icon.png' => '180 × 180 Apple',
        ) as $file => $label) {
            echo '<figure class="dzn-pwa-settings__icon"><img src="' . esc_url(PwaSettings::iconUrl($file)) . '" alt="" width="96" height="96"><figcaption>' . esc_html($label) . '</figcaption></figure>';
        }
        echo '</div>';
        if (PwaIconGenerator::available()) {
            echo '<p><label for="dzn-pwa-logo"><strong>Replace logo</strong></label><br>';
            echo '<input type="file" id="dzn-pwa-logo" name="dzn_pwa_logo" accept="image/png,image/jpeg,image/webp">';
            echo '<br><span class="dzn-settings-meta">PNG, JPEG or WebP; at least 64 × 64 and no more than 4000 × 4000 pixels.</span></p>';
            if ($customIcons) {
                echo '<p><label><input type="checkbox" name="remove_custom_icons" value="1"> Remove the custom logo and return to the bundled icon</label></p>';
            }
        } else {
            echo '<p class="dzn-settings-meta"><strong>Logo uploads are unavailable on this host because the GD image extension is missing.</strong> The existing icon stays in use; name and colour changes still save.</p>';
        }
        echo '<p class="dzn-settings-meta">A launcher may keep the old icon after a change. Uninstalling and reinstalling the app is the reliable way to refresh it.</p>';
        echo '</section>';

        echo '<p class="dzn-settings-actions"><button type="submit" class="button button-primary">Save app settings</button></p>';
        echo '</form>';

        echo '<section class="dzn-settings-card" id="app-install">';
        echo '<h2>Install and update</h2>';
        echo '<p class="dzn-settings-note">The public site shows an “Install app” button when the browser offers an install prompt. iPhone and iPad show the Safari “Add to Home Screen” instructions instead. Saved identity and icon changes rotate the service-worker URL, so open app windows receive the new shell on their next update check.</p>';
        echo '<table class="widefat striped dzn-settings-table"><tbody>';
        echo '<tr><th scope="row">Manifest</th><td><a href="' . esc_url(PwaShell::manifestUrl()) . '" target="_blank" rel="noopener noreferrer"><code dir="ltr">' . esc_html(PwaShell::manifestUrl()) . '</code></a></td></tr>';
        echo '<tr><th scope="row">Service worker</th><td><a href="' . esc_url(PwaShell::serviceWorkerUrl()) . '" target="_blank" rel="noopener noreferrer"><code dir="ltr">' . esc_html(PwaShell::serviceWorkerUrl()) . '</code></a></td></tr>';
        echo '<tr><th scope="row">Install surface</th><td>The public site header and the browser’s own install prompt.</td></tr>';
        echo '</tbody></table>';
        echo '</section>';

        echo '<section class="dzn-settings-card" id="app-reset">';
        echo '<h2>Reset to bundled defaults</h2>';
        echo '<p class="dzn-settings-note">This restores the Delnavazan name, description and brand colours and removes the generated custom icons. The uploaded logo remains in the Media Library and is not deleted.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Reset the app identity and remove the generated custom icons?\');">';
        wp_nonce_field(self::RESET_ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::RESET_ACTION) . '">';
        echo '<p class="dzn-settings-actions"><button type="submit" class="button">Reset app settings</button></p>';
        echo '</form>';
        echo '</section>';

        echo '</div>';
    }

    public static function handleSave(): void {
        self::authorize();
        check_admin_referer(self::SAVE_ACTION);

        $current = PwaSettings::all();
        $input = array(
            'name' => (string) wp_unslash($_POST['name'] ?? ''),
            'short_name' => (string) wp_unslash($_POST['short_name'] ?? ''),
            'description' => (string) wp_unslash($_POST['description'] ?? ''),
            'theme_color' => (string) wp_unslash($_POST['theme_color'] ?? ''),
            'background_color' => (string) wp_unslash($_POST['background_color'] ?? ''),
        );
        $input['theme_color'] = PwaSettings::sanitizeColor($input['theme_color'], $current['theme_color']);
        $input['background_color'] = PwaSettings::sanitizeColor($input['background_color'], $current['background_color']);
        $background = $input['background_color'];
        $backgroundChanged = $background !== $current['background_color'];
        $removeCustomIcons = !empty($_POST['remove_custom_icons']);
        $logoAttachmentId = $current['logo_attachment_id'];
        $iconsUpdatedAt = $current['icons_updated_at'];
        $newAttachmentId = 0;

        try {
            if (self::hasUploadedLogo()) {
                if (!PwaIconGenerator::available()) {
                    throw new \RuntimeException('gd_unavailable');
                }
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/media.php';
                require_once ABSPATH . 'wp-admin/includes/image.php';

                $attachmentId = media_handle_upload('dzn_pwa_logo', 0);
                if (is_wp_error($attachmentId)) {
                    throw new \RuntimeException('logo_upload_failed');
                }
                $newAttachmentId = (int) $attachmentId;
                $mime = (string) get_post_mime_type($newAttachmentId);
                if (!in_array($mime, array('image/png', 'image/jpeg', 'image/webp'), true)) {
                    throw new \RuntimeException('logo_type_invalid');
                }
                $source = (string) get_attached_file($newAttachmentId);
                PwaIconGenerator::generate($source, $background);
                $logoAttachmentId = $newAttachmentId;
                $iconsUpdatedAt = time();
            } elseif ($removeCustomIcons) {
                PwaIconGenerator::remove();
                $logoAttachmentId = 0;
                $iconsUpdatedAt = 0;
            } elseif ($backgroundChanged && $logoAttachmentId > 0 && PwaSettings::hasCustomIcons()) {
                $source = (string) get_attached_file($logoAttachmentId);
                if ('' !== $source && is_readable($source) && PwaIconGenerator::available()) {
                    PwaIconGenerator::generate($source, $background);
                    $iconsUpdatedAt = time();
                }
            }

            $input['logo_attachment_id'] = $logoAttachmentId;
            $input['icons_updated_at'] = $iconsUpdatedAt;
            PwaSettings::save($input);
        } catch (\Throwable $error) {
            if ($newAttachmentId > 0 && $newAttachmentId !== $current['logo_attachment_id']) {
                wp_delete_attachment($newAttachmentId, true);
            }
            self::redirect('save_failed');
        }

        self::redirect('saved');
    }

    public static function handleReset(): void {
        self::authorize();
        check_admin_referer(self::RESET_ACTION);
        PwaIconGenerator::remove();
        PwaSettings::reset();
        self::redirect('reset');
    }

    private static function authorize(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('Forbidden', 403);
        }
    }

    private static function hasUploadedLogo(): bool {
        $file = $_FILES['dzn_pwa_logo'] ?? null;
        return is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    private static function redirect(string $notice): void {
        wp_safe_redirect(add_query_arg(
            array('page' => self::MENU_SLUG, 'dzn_pwa_notice' => $notice),
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * @return array{0:string,1:string}|array{}
     */
    private static function notice(): array {
        $notice = isset($_GET['dzn_pwa_notice']) && is_scalar($_GET['dzn_pwa_notice'])
            ? sanitize_key(wp_unslash((string) $_GET['dzn_pwa_notice']))
            : '';
        if ('saved' === $notice) {
            return array('success', 'App settings saved. The manifest, page head and worker cache version now use the new values.');
        }
        if ('reset' === $notice) {
            return array('success', 'App settings reset to the bundled Delnavazan identity and icon.');
        }
        if ('save_failed' === $notice) {
            return array('error', 'The app settings were not saved. Use a PNG, JPEG or WebP logo between 64 and 4000 pixels and try again. If the host lacks the GD image extension, only name and colour changes are available.');
        }
        return array();
    }

    private static function textRow(string $name, string $label, string $value, int $limit, bool $required, string $description): void {
        $id = 'dzn-pwa-' . str_replace('_', '-', $name);
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label></th><td>';
        echo '<input type="text" class="regular-text" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" maxlength="' . esc_attr((string) $limit) . '"' . ($required ? ' required' : '') . '>';
        echo '<p class="description">' . esc_html($description) . '</p></td></tr>';
    }

    private static function colorRow(string $name, string $label, string $value): void {
        $id = 'dzn-pwa-' . str_replace('_', '-', $name);
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label></th><td>';
        echo '<input type="color" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        echo ' <code dir="ltr">' . esc_html($value) . '</code>';
        echo '<p class="description">A six-digit hexadecimal colour.</p></td></tr>';
    }
}
