<?php
namespace Delnavazan\Platform\Portals;

/**
 * Enforces the read-only half of a Support View.
 *
 * A Support View is a real WordPress session for the person being viewed, so the
 * portal renders exactly what they see. That makes this guard the safety
 * boundary: while the view is live it refuses every state-changing request, keeps
 * the operator out of wp-admin, and only lets the target portal's own pages and
 * static assets load. When the view expires or its server-side record is gone it
 * restores the operator only with verified server-side session evidence; otherwise
 * it destroys the target session and requires explicit reauthentication.
 */
final class SupportViewRequestGuard {

    public static function register(): void {
        if (!function_exists('add_action')) return;
        add_action('init', array(__CLASS__, 'enforce'), 0);
    }

    public static function enforce(): void {
        if (defined('WP_CLI') && WP_CLI) return;
        if (function_exists('wp_doing_cron') && wp_doing_cron()) return;

        $actualMethod = self::actualMethod();
        $method = self::effectiveMethod($actualMethod);
        $path = self::path();
        $action = isset($_POST['action']) && is_scalar($_POST['action'])
            ? sanitize_key(wp_unslash((string) $_POST['action'])) : '';

        // The view's own start, end and mode commands always run, but only as the exact
        // POST admin-post.php handler requests they are registered for. An override or
        // unrelated route carrying one of these action names must not bypass read-only
        // refusal and path containment.
        if ($actualMethod === 'POST' && self::isAdminPostPath($path)
            && in_array($action, array(
                \Delnavazan\Platform\Admin\Controller\SupportViewController::END,
                \Delnavazan\Platform\Admin\Controller\SupportViewController::START,
                \Delnavazan\Platform\Admin\Controller\SupportViewController::MODE,
            ), true)) return;

        $context = SupportViewSessionService::context();
        if ($context === null) {
            // A browser left switched after the record expired or was cleared:
            // recover only with server-side evidence; otherwise the target
            // session is destroyed and reauthentication is required.
            if (SupportViewSessionService::hasSwitchCookie() || SupportViewSessionService::hasTargetSessionMarker()) {
                if (SupportViewSessionService::recover()) self::toAdmin();
                // A still-bound target session must never fall through as an ordinary login,
                // even if session-store revocation could not be proven.
                if (SupportViewSessionService::isCurrentUserBoundTarget()) {
                    SupportViewSessionService::clearCurrentAuthentication();
                    self::toLogin();
                }
                // A preserved unrelated logged-in user remains authenticated; only
                // a cleared/never-authenticated browser is sent to login.
                if (function_exists('get_current_user_id') && (int) get_current_user_id() > 0) return;
                self::toLogin();
            }
            return;
        }

        $full = SupportViewSessionService::isFull($context);
        // State-changing includes any non-safe actual or effective method (a request
        // override may escalate, never downgrade a real POST to GET) and the admin-post
        // endpoint, whose registered handlers can mutate state even on GET.
        $safeMethods = array('GET', 'HEAD', 'OPTIONS');
        $stateChanging = !in_array($actualMethod, $safeMethods, true)
            || !in_array($method, $safeMethods, true)
            || self::isAdminPostPath($path);
        if ($stateChanging) {
            if (!$full) {
                SupportViewSessionService::recordBlocked($action !== '' ? 'action:' . $action : 'method:' . strtolower($method));
                self::deny('این نما فقط خواندنی است. برای انجام این کار، از خودِ ' . self::personLabel($context) . ' بخواهید آن را انجام دهد.', $context);
            }
            // Full access is deliberate and bounded: every potentially mutating request
            // must be durably recorded before it can proceed as the person's action.
            if (!SupportViewSessionService::recordWrite($action !== '' ? 'action:' . $action : 'method:' . strtolower($method))) {
                self::deny('ثبت رویداد ممیزی ممکن نشد؛ این عملیات انجام نشد. دوباره تلاش کنید.', $context);
            }
        }

        if (self::isAdminPath($path) && !self::isAjaxPath($path) && !($full && self::isAdminPostPath($path))) {
            self::toPortal($context);
        }
        if (self::allows($path, $context) || ($full && self::isAdminPostPath($path))) return;

        self::deny('این صفحه بخشی از نمای پشتیبانی نیست و باز نمی‌شود. برای ادامه، به پرتال برگردید.', $context);
    }

    /** @param array<string,mixed> $context */
    private static function personLabel(array $context): string {
        $label = (string) ($context['kind'] ?? '') === SupportViewSessionService::KIND_TEACHER ? 'مدرس' : 'هنرجو';
        $name = trim((string) ($context['display_name'] ?? ''));
        return $name !== '' ? $label . ' (' . $name . ')' : $label;
    }

    /** @param array<string,mixed> $context */
    private static function allows(string $path, array $context): bool {
        $portal = self::portalPath((string) ($context['kind'] ?? ''));
        if ($path === rtrim($portal, '/') || str_starts_with($path, $portal)) return true;
        foreach (array('/wp-content/', '/wp-includes/', '/wp-json/', '/wp-admin/admin-ajax.php', '/favicon.ico', '/robots.txt') as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix)) return true;
        }
        return false;
    }

    private static function actualMethod(): string {
        return strtoupper(trim((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')));
    }

    private static function effectiveMethod(?string $actual = null): string {
        $method = $actual ?? self::actualMethod();
        $override = $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? ($_REQUEST['_method'] ?? '');
        if (is_string($override) && trim($override) !== '') {
            $candidate = strtoupper(trim($override));
            if (preg_match('/^[A-Z]{3,10}$/D', $candidate) === 1) $method = $candidate;
        }
        return $method;
    }

    private static function path(): string {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        if ($path === '') $path = '/';
        return '/' . ltrim($path, '/');
    }

    private static function portalPath(string $kind): string {
        $kind = $kind === SupportViewSessionService::KIND_TEACHER ? 'teacher' : 'student';
        $path = (string) parse_url(home_url('/' . $kind . '-portal/'), PHP_URL_PATH);
        if ($path === '') $path = '/' . $kind . '-portal/';
        return '/' . ltrim($path, '/');
    }

    private static function isAdminPath(string $path): bool {
        return str_starts_with($path, '/wp-admin');
    }

    private static function isAjaxPath(string $path): bool {
        return str_ends_with($path, '/wp-admin/admin-ajax.php');
    }

    /** The admin-post endpoint is how a portal form submits; it must stay reachable in full access. */
    private static function isAdminPostPath(string $path): bool {
        return str_ends_with($path, '/wp-admin/admin-post.php');
    }

    /** @param array<string,mixed> $context */
    private static function toPortal(array $context): void {
        if (!function_exists('wp_safe_redirect')) return;
        wp_safe_redirect(home_url('/' . ((string) ($context['kind'] ?? '') === SupportViewSessionService::KIND_TEACHER ? 'teacher' : 'student') . '-portal/'));
        exit;
    }

    private static function toAdmin(): void {
        if (!function_exists('wp_safe_redirect')) return;
        wp_safe_redirect(admin_url('admin.php?page=dzn-student'));
        exit;
    }

    private static function toLogin(): void {
        $url = function_exists('wp_login_url') ? wp_login_url() : home_url('/wp-login.php');
        if (function_exists('wp_safe_redirect')) wp_safe_redirect($url);
        exit;
    }

    /** @param array<string,mixed> $context */
    private static function deny(string $message, array $context): void {
        if (function_exists('status_header')) status_header(403);
        if (function_exists('nocache_headers')) nocache_headers();
        $portal = home_url('/' . ((string) ($context['kind'] ?? '') === SupportViewSessionService::KIND_TEACHER ? 'teacher' : 'student') . '-portal/');
        // A refusal must never be a dead end: the operator can go straight back to
        // the portal, and the Exit command is reachable from here as well.
        $html = '<div dir="rtl" style="font-family:Tahoma,sans-serif;line-height:1.9">'
            . '<p><strong>نمای پشتیبانی — فقط خواندنی</strong></p>'
            . '<p>' . esc_html($message) . '</p>'
            . '<p><a href="' . esc_url($portal) . '">بازگشت به پرتال</a></p>'
            . '<p>برای پایان دادن به این نما، از دکمهٔ «خروج از نمای پشتیبانی» در بالای پرتال یا دکمهٔ زیر استفاده کنید.</p>'
            . \Delnavazan\Platform\Admin\Controller\SupportViewController::exitForm((string) ($context['return_url'] ?? ''))
            . '</div>';
        if (function_exists('wp_die')) wp_die($html, 'نمای پشتیبانی', array('response' => 403));
        exit;
    }
}
