<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Portals\SupportViewSessionService;

/**
 * Start and end an administrator Support View.
 *
 * Starting signs this browser in as the target person so the portal renders
 * exactly what they see; SupportViewRequestGuard keeps that session read-only.
 * Ending restores the operator's own session without a password prompt.
 */
final class SupportViewController {
    public const START = 'dzn_support_view_start';
    public const END = 'dzn_support_view_end';

    public static function register(): void {
        add_action('admin_post_' . self::START, array(__CLASS__, 'handleStart'));
        add_action('admin_post_' . self::END, array(__CLASS__, 'handleEnd'));
        add_action('admin_notices', array(__CLASS__, 'notice'));
    }

    /** One entry-point form for a Student record, Teacher record or CRM row. */
    public static function button(string $kind, int $id, string $returnUrl = ''): string {
        if (!SupportViewSessionService::canStart()) return '';
        if ($id < 1 || !in_array($kind, SupportViewSessionService::kinds(), true)) return '';
        $returnUrl = self::safeReturnUrl($returnUrl);
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-support-view-start">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr(self::START) . '">';
        $html .= '<input type="hidden" name="kind" value="' . esc_attr($kind) . '">';
        $html .= '<input type="hidden" name="id" value="' . esc_attr((string) $id) . '">';
        $html .= '<input type="hidden" name="return" value="' . esc_attr($returnUrl) . '">';
        $html .= wp_nonce_field(self::START, '_wpnonce', true, false);
        $html .= '<button type="submit" formtarget="_blank" class="button dzn-support-view-start__button" title="Opens this person’s portal in a new window, signed in as them and read-only. Every action is refused; their account is not changed.">Support view</button>';
        return $html . '</form>';
    }

    /** The banner's exit control, rendered inside the portal. */
    public static function exitForm(string $returnUrl = ''): string {
        $returnUrl = self::safeReturnUrl($returnUrl);
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-support-view-exit">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr(self::END) . '">';
        $html .= '<input type="hidden" name="return" value="' . esc_attr($returnUrl) . '">';
        $html .= wp_nonce_field(self::END, '_wpnonce', true, false);
        $html .= '<button type="submit" class="dzn-support-view-banner__exit">' . esc_html('خروج از نمای پشتیبانی') . '</button>';
        return $html . '</form>';
    }

    public static function handleStart(): void {
        // A start that arrives while a view is already open (a refreshed or
        // replayed form, or a click from a page rendered before the switch) is not
        // an error: this browser is already that person, so open their portal.
        $active = SupportViewSessionService::context();
        if (is_array($active)) {
            wp_safe_redirect(home_url('/' . (string) ($active['kind'] ?? 'student') . '-portal/'));
            exit;
        }
        // A stale switch cookie (expired view, cleared record) leaves this browser
        // signed in as the person; restore the operator before refusing anything.
        if (SupportViewSessionService::hasSwitchCookie()) {
            SupportViewSessionService::recover();
            wp_safe_redirect(admin_url('admin.php?page=dzn-student'));
            exit;
        }
        if (!SupportViewSessionService::canStart()) wp_die('Forbidden', '', array('response' => 403));
        check_admin_referer(self::START);
        $kind = sanitize_key(wp_unslash((string) ($_POST['kind'] ?? '')));
        $id = absint($_POST['id'] ?? 0);
        $returnUrl = self::safeReturnUrl(wp_unslash((string) ($_POST['return'] ?? '')));
        try {
            $context = SupportViewSessionService::start($kind, $id, $returnUrl);
        } catch (\Throwable $e) {
            $code = $e instanceof \InvalidArgumentException ? $e->getMessage() : 'support_view_unavailable';
            $back = $returnUrl !== '' ? $returnUrl : admin_url('admin.php?page=dzn-student');
            wp_safe_redirect(add_query_arg('dzn_support_view_error', rawurlencode($code), $back));
            exit;
        }
        wp_safe_redirect(home_url('/' . (string) ($context['kind'] ?? 'student') . '-portal/'));
        exit;
    }

    public static function handleEnd(): void {
        check_admin_referer(self::END);
        $context = SupportViewSessionService::context();
        if (!is_array($context)) {
            // Nothing to end, but a stale switch cookie must not survive and leave
            // this browser unable to start a new view.
            SupportViewSessionService::end(null);
            wp_safe_redirect(admin_url('admin.php?page=dzn-student'));
            exit;
        }
        $returnUrl = self::safeReturnUrl((string) ($context['return_url'] ?? ''));
        SupportViewSessionService::end($context);
        wp_safe_redirect($returnUrl !== '' ? $returnUrl : admin_url('admin.php?page=dzn-student'));
        exit;
    }

    public static function notice(): void {
        $code = isset($_GET['dzn_support_view_error']) ? sanitize_key(wp_unslash((string) $_GET['dzn_support_view_error'])) : '';
        if ($code === '') return;
        $messages = array(
            'support_view_not_permitted' => 'Only a WordPress administrator can open a Support view.',
            'support_view_not_owner' => 'Only the account that owns Support view can open it.',
            'support_view_target_invalid' => 'That record is archived or incomplete, so its portal cannot be viewed.',
            'support_view_target_not_linked' => 'This person has not linked a portal account yet, so there is no portal to view.',
            'support_view_target_ambiguous' => 'This person has more than one active portal account; resolve the link before opening a Support view.',
            'support_view_self' => 'You are already signed in as this person, so a Support view would add nothing.',
            'support_view_unavailable' => 'The Support view could not be opened. Try again from the record.',
        );
        echo '<div class="notice notice-error"><p>' . esc_html($messages[$code] ?? 'The Support view could not be opened.') . '</p></div>';
    }

    private static function safeReturnUrl(string $url): string {
        $url = trim($url);
        if ($url === '') return '';
        $validated = (string) wp_validate_redirect($url, '');
        if ($validated === '' || !str_starts_with($validated, admin_url())) return '';
        return $validated;
    }
}
