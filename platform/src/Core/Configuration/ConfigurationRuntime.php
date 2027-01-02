<?php
namespace Delnavazan\Platform\Core\Configuration;

/** Read-only runtime consumption of published configuration. Drafts never reach these helpers. */
final class ConfigurationRuntime {
    private static ?ConfigurationService $service = null;

    public static function service(): ConfigurationService {
        if (self::$service === null) {
            self::$service = new ConfigurationService(new WordPressConfigurationRepository(), static function (int $id): bool {
                return function_exists('wp_attachment_is_image') && wp_attachment_is_image($id) && get_post_type($id) === 'attachment';
            });
        }
        return self::$service;
    }
    public static function reset(): void { self::$service = null; }
    public static function value(string $key) { return self::service()->current($key); }
    public static function text(string $key): string { $value = self::value($key); return is_scalar($value) ? trim((string) $value) : ''; }
    public static function flag(string $key): bool { return (bool) self::value($key); }
    public static function integer(string $key, int $default = 0): int { $value = self::value($key); return is_numeric($value) ? (int) $value : $default; }

    public static function register(): void {
        if (!function_exists('add_action')) return;
        add_action('wp_head', array(__CLASS__, 'renderThemeStyles'), 30);
        add_action('admin_head', array(__CLASS__, 'renderAdminStyles'), 30);
        add_action('wp_body_open', array(__CLASS__, 'renderPublicAnnouncements'), 20);
        add_filter('pre_get_document_title', array(__CLASS__, 'filterDocumentTitle'), 20);
        add_action('wp_head', array(__CLASS__, 'renderSeoMeta'), 1);
    }
    public static function fontStack(string $key): string {
        $map = array(
            'vazirmatn' => "Vazirmatn, Tahoma, Arial, sans-serif",
            'system' => "system-ui, -apple-system, 'Segoe UI', Tahoma, sans-serif",
            'tahoma' => "Tahoma, Arial, sans-serif",
            'serif' => "Georgia, 'Times New Roman', serif",
            'display' => "'Cormorant Garamond', Georgia, serif",
        );
        return $map[self::text($key)] ?? $map['vazirmatn'];
    }
    public static function themeTokenCss(): string {
        $colors = array(
            'appearance.color.background' => '--dzn-color-background', 'appearance.color.surface' => '--dzn-color-surface',
            'appearance.color.text_primary' => '--dzn-color-text-primary', 'appearance.color.primary' => '--dzn-color-action-primary',
            'appearance.color.primary_hover' => '--dzn-color-action-primary-hover', 'appearance.color.accent' => '--dzn-color-accent',
            'appearance.color.highlight' => '--dzn-color-highlight',
        );
        $css = ':root{';
        foreach ($colors as $key => $var) $css .= $var . ':' . self::text($key) . ';';
        $css .= '--dzn-font-body:' . self::fontStack('appearance.typography.body') . ';';
        $css .= '--dzn-font-display:' . self::fontStack('appearance.typography.display') . ';';
        $radius = array('default' => array('.25rem', '.5rem', '1rem', '1.5rem'), 'compact' => array('.125rem', '.25rem', '.5rem', '.75rem'), 'rounded' => array('.375rem', '.75rem', '1.25rem', '2rem'), 'square' => array('0', '0', '0', '0'));
        $scale = $radius[self::text('appearance.radius')] ?? $radius['default'];
        $css .= '--dzn-radius-xs:' . $scale[0] . ';--dzn-radius-sm:' . $scale[1] . ';--dzn-radius-md:' . $scale[2] . ';--dzn-radius-lg:' . $scale[3] . ';';
        $spacing = array('default' => array('.25rem', '.5rem', '.75rem', '1rem', '1.5rem', '2rem', '3rem', '4.5rem'), 'compact' => array('.125rem', '.375rem', '.5rem', '.75rem', '1rem', '1.5rem', '2rem', '3rem'), 'spacious' => array('.375rem', '.75rem', '1rem', '1.375rem', '2rem', '2.75rem', '4rem', '6rem'));
        $space = $spacing[self::text('appearance.spacing')] ?? $spacing['default'];
        foreach ($space as $index => $value) $css .= '--dzn-space-' . ($index + 1) . ':' . $value . ';';
        if (self::text('appearance.layout.container') === 'wide') $css .= '--dzn-container-max:86rem;--dzn-wide:86rem;';
        $css .= '}';
        if (self::text('appearance.button.style') === 'outline') $css .= '.dzn-button,.wp-element-button,.wp-block-button__link{background:transparent!important;color:var(--dzn-color-action-primary)!important;border:2px solid var(--dzn-color-action-primary)!important;}';
        if (self::text('appearance.button.style') === 'soft') $css .= '.dzn-btn--primary,.dzn-button--primary{box-shadow:none!important;filter:saturate(.85);}';
        return $css;
    }
    public static function renderThemeStyles(): void {
        $css = self::themeTokenCss();
        if ($css !== '') echo "<style id=\"dzn-config-tokens\">" . wp_strip_all_tags($css) . "</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- validated allowlisted token values
    }
    public static function logoUrl(): string {
        $id = self::integer('appearance.logo_attachment_id', 0);
        if ($id > 0 && function_exists('wp_get_attachment_image_url')) {
            $url = wp_get_attachment_image_url($id, 'full');
            if (is_string($url) && $url !== '') return $url;
        }
        return '';
    }
    public static function approvedIconSvg(string $key = 'appearance.approved_icon'): string {
        $icons = array(
            'music' => '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>',
            'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
            'bell' => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/>',
            'star' => '<polygon points="12 2 15 9 22 9 16 14 18 22 12 17 6 22 8 14 2 9 9 9"/>',
            'book' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        );
        $choice = self::text($key);
        if (!isset($icons[$choice])) return '';
        return '<svg class="dzn-config-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $icons[$choice] . '</svg>';
    }
    public static function translation(string $term, string $locale = 'fa', array $variables = array()): string {
        $locale = in_array($locale, array('fa', 'en'), true) ? $locale : 'fa';
        $primary = self::text('translation.' . $term . '.' . $locale);
        $fallback = self::text('translation.' . $term . '.' . ($locale === 'fa' ? 'en' : 'fa'));
        $value = $primary !== '' ? $primary : $fallback;
        foreach ($variables as $name => $replacement) $value = str_replace('{' . $name . '}', (string) $replacement, $value);
        return $value;
    }
    public static function reminderLeadSeconds(string $kind, int $defaultSeconds = 86400): int {
        $key = $kind === 'intro' ? 'business.reminder.intro_lead_minutes' : 'business.reminder.lesson_lead_minutes';
        try { $minutes = self::integer($key, (int) round($defaultSeconds / 60)); } catch (\Throwable $error) { $minutes = (int) round($defaultSeconds / 60); }
        if ($minutes < 5 || $minutes > 10080) $minutes = (int) round($defaultSeconds / 60);
        return $minutes * 60;
    }
    public static function navigationEntry(string $id, string $defaultLabel, int $defaultOrder): array {
        $label = trim(self::text('navigation.admin.' . $id . '.label'));
        $order = self::integer('navigation.admin.' . $id . '.order', $defaultOrder);
        $visible = self::flag('navigation.admin.' . $id . '.visible');
        $audience = self::text('navigation.admin.' . $id . '.audience');
        if ($audience === 'administrator') {
            $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
            $roles = $user && isset($user->roles) ? (array) $user->roles : array();
            if (!in_array('administrator', $roles, true)) $visible = false;
        }
        return array('label' => $label !== '' ? $label : $defaultLabel, 'order' => $order, 'visible' => $visible, 'audience' => $audience === 'administrator' ? 'administrator' : 'all');
    }
    public static function activeAnnouncements(string $audience): array {
        $items = self::value('announcements.items');
        if (!is_array($items)) return array();
        $now = gmdate('Y-m-d H:i:s');
        $out = array();
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['enabled'])) continue;
            $target = (string) ($item['audience'] ?? 'public');
            if ($audience === 'public') {
                if (!in_array($target, array('public', 'all'), true)) continue;
                if (!self::flag('feature.public_announcements')) continue;
            } elseif ($audience === 'student') {
                if (!in_array($target, array('student', 'all'), true)) continue;
                if (!self::flag('feature.portal_student_announcements')) continue;
            } elseif ($audience === 'teacher') {
                if (!in_array($target, array('teacher', 'all'), true)) continue;
                if (!self::flag('feature.portal_teacher_announcements')) continue;
            } else continue;
            if (!empty($item['starts_at']) && $now < (string) $item['starts_at']) continue;
            if (!empty($item['ends_at']) && $now > (string) $item['ends_at']) continue;
            $out[] = $item;
        }
        return $out;
    }
    public static function publicNoticeHtml(): string {
        $html = trim(self::text('content.home.notice_html'));
        if ($html === '' || !function_exists('wp_kses_post')) return '';
        return wp_kses_post($html);
    }
    public static function dashboardInstructionsHtml(): string {
        if (!self::flag('feature.dashboard_instructions')) return '';
        $text = trim(self::text('content.admin.dashboard_instructions'));
        return $text === '' ? '' : '<div class="notice notice-info dzn-config-instructions"><p>' . esc_html($text) . '</p></div>';
    }
    /** Mandatory factual continuity notice while the emergency suspension is active or corrupt. */
    private static function emergencySuspensionAnnouncement(string $audience): ?array {
        if (!in_array($audience, array('public', 'student', 'teacher'), true)) return null;
        $class = '\\Delnavazan\\Platform\\Core\\Application\\EmergencySuspensionService';
        if (!class_exists($class)) return null;
        try {
            if (!$class::isActive()) return null;
        } catch (\Throwable $error) {
            return null;
        }
        $copy = array(
            'public' => array(
                'title' => 'ثبت درخواست کلاس آشنایی موقتاً متوقف شده است',
                'message' => 'به‌دلیل اختلال گستردهٔ اینترنت در ایران، ثبت درخواست جدید کلاس آشنایی موقتاً متوقف شده است. درخواست‌های ثبت‌شده و فهرست انتظار موجود محفوظ می‌ماند و حساب کاربری شما در دسترس است. برای هماهنگی با پشتیبانی دلنوازان تماس بگیرید.',
            ),
            'student' => array(
                'title' => 'کلاس‌ها و مهلت‌های شما در دورهٔ اختلال اینترنت محافظت شده است',
                'message' => 'تعلیق سراسری اضطراری آموزشگاه فعّال است. ثبت خودکار پایان کلاس‌ها و نتیجهٔ آشنایی‌های محافظت‌شده، ثبت حضور جلسات محافظت‌شده و مهلت‌های پرداخت مرتبط تا زمان بازگشایی متوقف شده است. جلسات و حساب شما حفظ می‌شود؛ برای هماهنگی با پشتیبانی دلنوازان تماس بگیرید.',
            ),
            'teacher' => array(
                'title' => 'تعلیق سراسری اضطراری آموزشگاه فعّال است',
                'message' => 'ثبت نتیجه و حضور برای کلاس‌های محافظت‌شده و ثبت خودکار پایان کلاس‌ها و آشنایی تا زمان بازگشایی یا مجوز استثنای مدرس متوقف شده است. کلاس‌ها و سابقهٔ شما حفظ می‌شود؛ برای هماهنگی با مدیر هنری تماس بگیرید.',
            ),
        );
        return array(
            'id' => 'dzn-emergency-continuity-suspension',
            'eyebrow' => 'اطلاعیهٔ اضطراری',
            'title' => $copy[$audience]['title'],
            'message' => $copy[$audience]['message'],
            'style' => 'warning',
            'state' => 'reminder',
        );
    }
    public static function renderPublicAnnouncements(): void {
        $emergency = self::emergencySuspensionAnnouncement('public');
        if ($emergency !== null) {
            echo '<div class="dzn-public-announcement dzn-public-announcement--warning dzn-public-announcement--emergency" role="status" data-dzn-emergency-announcement="public">';
            echo '<strong>' . esc_html($emergency['eyebrow']) . ': ' . esc_html($emergency['title']) . '</strong> ';
            echo '<span>' . esc_html($emergency['message']) . '</span>';
            echo '</div>';
        } else {
            $items = self::activeAnnouncements('public');
            if ($items) {
                $item = $items[0];
                $style = trim((string) ($item['style'] ?? '')); if ($style === '') $style = self::text('appearance.banner.style');
                $style = in_array($style, array('notice', 'info', 'warning', 'maintenance'), true) ? $style : 'notice';
                $label = self::translation('common.announcement_label', 'fa');
                echo '<div class="dzn-public-announcement dzn-public-announcement--' . esc_attr($style) . '" role="status">';
                echo '<strong>' . esc_html($label !== '' ? $label : 'اطلاعیه') . ': ' . esc_html((string) $item['title']) . '</strong> ';
                echo '<span>' . esc_html((string) $item['message']) . '</span>';
                if (!empty($item['link_url']) && function_exists('wp_kses_post')) echo ' ' . wp_kses_post('<a href="' . esc_url((string) $item['link_url']) . '">' . esc_html((string) ($item['link_label'] ?? '')) . '</a>');
                echo '</div>';
            }
        }
        $notice = self::publicNoticeHtml();
        if ($notice !== '' && (!function_exists('is_front_page') || is_front_page())) {
            echo '<div class="dzn-public-notice">' . $notice . '</div>';
        }
    }
    public static function portalAnnouncement(string $audience): ?array {
        $emergency = self::emergencySuspensionAnnouncement($audience);
        if ($emergency !== null) return $emergency;
        $items = self::activeAnnouncements($audience);
        if (!$items) return null;
        $item = $items[0];
        $label = self::translation('common.announcement_label', 'fa');
        $style = trim((string) ($item['style'] ?? '')); if ($style === '') $style = self::text('appearance.banner.style'); if (!in_array($style, array('notice','info','warning','maintenance'), true)) $style = 'notice'; $state = $style === 'maintenance' ? 'technical' : ($style === 'warning' ? 'reminder' : 'general');
            return array('id' => (string) ($item['id'] ?? 'announcement'), 'eyebrow' => $label !== '' ? $label : 'اطلاعیه', 'title' => (string) $item['title'], 'message' => (string) $item['message'], 'style' => $style, 'state' => $state);
    }
    public static function portalHelp(string $audience): string {
        $text = trim(self::text($audience === 'teacher' ? 'content.portal.teacher_help' : 'content.portal.student_help'));
        return $text;
    }
    public static function policyWording(string $slug): string {
        return trim(self::text('policy.' . $slug . '.wording'));
    }

    /** Compact density and token overrides for every administrator screen in the Academy shell. */
    public static function renderAdminStyles(): void {
        $density = self::text('appearance.dashboard.density');
        $css = self::themeTokenCss();
        echo '<style id="dzn-admin-config-tokens">' . wp_strip_all_tags($css) . '</style>';
        if ($density === 'compact') echo '<style id="dzn-admin-compact-density">body.dzn-admin-compact .dzn-admin-shell__tabs a{padding-top:4px;padding-bottom:4px}body.dzn-admin-compact .wrap{margin-top:6px}body.dzn-admin-compact .dzn-settings-page h2{margin-top:8px}</style>';
    }

    public static function filterDocumentTitle($title) {
        if (is_admin() || (function_exists('is_front_page') && !is_front_page())) return $title;
        $custom = self::text('content.seo.home_title');
        return $custom !== '' ? $custom : $title;
    }
    public static function renderSeoMeta(): void {
        if (is_admin() || (function_exists('is_front_page') && !is_front_page())) return;
        $description = self::text('content.seo.home_description');
        if ($description !== '') echo '<meta name="description" content="' . esc_attr($description) . '">' . "\n";
    }
}
