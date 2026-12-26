<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Portals\SupportViewSessionService;

/**
 * Start and end an administrator Support View.
 *
 * Starting signs this browser in as the target person so the portal renders
 * exactly what they see; SupportViewRequestGuard keeps that session read-only.
 * Ending restores the operator's own session only when its saved server-side
 * session evidence still verifies; otherwise the target session is destroyed
 * and explicit reauthentication is required.
 */
final class SupportViewController {
    public const START = 'dzn_support_view_start';
    public const END = 'dzn_support_view_end';
    public const MODE = 'dzn_support_view_mode';

    public static function register(): void {
        add_action('admin_post_' . self::START, array(__CLASS__, 'handleStart'));
        add_action('admin_post_' . self::END, array(__CLASS__, 'handleEnd'));
        add_action('admin_post_' . self::MODE, array(__CLASS__, 'handleMode'));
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

    /**
     * The banner control that lifts or restores the read-only boundary.
     *
     * @param array<string,mixed> $context
     */
    public static function modeForm(array $context): string {
        $full = SupportViewSessionService::isFull($context);
        $target = $full ? SupportViewSessionService::MODE_READ_ONLY : SupportViewSessionService::MODE_FULL;
        $label = $full ? 'بازگشت به فقط خواندنی' : 'فعال‌سازی دسترسی کامل';
        $title = $full
            ? 'Restore the read-only boundary.'
            : 'Allow real actions in this view. They are recorded as the person’s own and cannot be undone.';
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-support-view-mode">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr(self::MODE) . '">';
        $html .= '<input type="hidden" name="mode" value="' . esc_attr($target) . '">';
        $html .= wp_nonce_field(self::MODE, '_wpnonce', true, false);
        $html .= '<button type="submit" class="dzn-support-view-banner__mode' . ($full ? ' is-full' : '') . '" title="' . esc_attr($title) . '">' . esc_html($label) . '</button>';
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
        // A stale switch cookie or target-session marker (expired view, cleared
        // record) leaves this browser signed in as the person; recover with
        // server-side evidence or destroy the target session before refusing.
        if (SupportViewSessionService::hasSwitchCookie() || SupportViewSessionService::hasTargetSessionMarker()) {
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
            // Expired or absent context: recover with server-side evidence or
            // destroy the target session and require reauthentication.
            SupportViewSessionService::recover();
            wp_safe_redirect(admin_url('admin.php?page=dzn-student'));
            exit;
        }
        $returnUrl = self::safeReturnUrl((string) ($context['return_url'] ?? ''));
        SupportViewSessionService::end($context);
        wp_safe_redirect($returnUrl !== '' ? $returnUrl : admin_url('admin.php?page=dzn-student'));
        exit;
    }

    /**
     * Lift or restore the read-only boundary of the live view.
     *
     * Only the account that already holds the view can change its mode, and the
     * change is audited by the service.
     */
    public static function handleMode(): void {
        check_admin_referer(self::MODE);
        $context = SupportViewSessionService::context();
        if (!is_array($context)) {
            SupportViewSessionService::recover();
            wp_safe_redirect(admin_url('admin.php?page=dzn-student'));
            exit;
        }
        // The browser is signed in as the person here, so the capability must be
        // proven on the operator who opened the view, not on the current session.
        $actor = (int) ($context['actor_id'] ?? 0);
        if ($actor < 1 || !user_can($actor, SupportViewSessionService::CAPABILITY)) wp_die('Forbidden', '', array('response' => 403));
        $mode = sanitize_key(wp_unslash((string) ($_POST['mode'] ?? '')));
        $failure = null;
        $updated = SupportViewSessionService::setMode($mode, $context, $failure);
        if (!is_array($updated)) {
            if ($mode === SupportViewSessionService::MODE_READ_ONLY) {
                // Demotion failure closes the view safely; send the operator to the admin
                // surface where the visible notice reports the mode failure.
                $back = admin_url('admin.php?page=dzn-student&dzn_support_view_error=support_view_mode_failed');
                wp_safe_redirect($back);
                exit;
            }
            $message = match ($failure) {
                'storage_failed' => 'The read-only boundary could not be lifted because the saved mode could not be persisted. The view remains read-only.',
                'audit_failed' => 'The read-only boundary could not be lifted because the required audit event could not be recorded. The view remains read-only.',
                default => 'The read-only boundary could not be lifted because the live Support view could not be verified. The view remains read-only.',
            };
            wp_die($message, '', array('response' => 503));
        }
        $context = $updated;
        wp_safe_redirect(home_url('/' . (string) ($context['kind'] ?? 'student') . '-portal/'));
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
            'support_view_mode_failed' => 'The Support view mode could not be saved or audited. A downgrade that could not be persisted closed the view safely.',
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
