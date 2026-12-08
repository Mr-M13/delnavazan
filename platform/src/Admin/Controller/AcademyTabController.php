<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\View\AcademyTabView;
use Delnavazan\Platform\Core\Application\AcademyTabReadService;

/**
 * The Academy tab: the joined introduction and enrolment ledger.
 *
 * The controller only reads. Its one command is a validated "Open record" handoff to
 * the workspace that already owns the next decision, so the tab can grow the real
 * per-row function without inventing a second write authority here.
 */
final class AcademyTabController {
    public const PAGE = 'dzn-academy';
    public const ACTION = 'dzn_academy_row_action';
    public const CAP = Menu::ENROLMENT_WORKSPACE_CAP;

    public static function register(): void {
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handlePost'));
    }

    public static function screen(): void {
        if (!current_user_can(self::CAP)) {
            wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        }
        $read = new AcademyTabReadService();
        AcademyTabView::render(
            $read->canReadIntros() ? $read->intros() : null,
            $read->canReadEnrolments() ? $read->enrolments() : null,
            self::notice()
        );
    }

    /**
     * One authenticated row handoff. The destination is built from a server-resolved
     * record id, never from a posted URL.
     */
    public static function handlePost(): void {
        if (!current_user_can(self::CAP)) {
            wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        }
        check_admin_referer(self::ACTION);

        $operation = sanitize_key((string) ($_POST['operation'] ?? ''));
        $kind = sanitize_key((string) ($_POST['kind'] ?? ''));
        $read = new AcademyTabReadService();

        if ($operation !== 'open') {
            self::redirect('That row action is not available yet.');
        }

        if ($kind === 'intro') {
            if (!$read->canReadIntros()) self::forbidden();
            $requestId = absint($_POST['request_id'] ?? 0);
            if ($requestId < 1) self::redirect('Choose an introduction first.');
            wp_safe_redirect(admin_url('admin.php?page=dzn-enrolment-workspace&request_id=' . $requestId));
            exit;
        }

        if ($kind === 'enrolment') {
            if (!$read->canReadEnrolments()) self::forbidden();
            $enrolmentId = absint($_POST['enrolment_id'] ?? 0);
            if ($enrolmentId < 1) self::redirect('Choose an enrolment first.');
            wp_safe_redirect(admin_url('admin.php?page=dzn-enrolment&id=' . $enrolmentId));
            exit;
        }

        self::redirect('Choose a record to open.');
    }

    /** @return array{message:string,error:bool}|null */
    private static function notice(): ?array {
        $key = 'dzn_academy_notice_' . get_current_user_id();
        $notice = get_transient($key);
        if (!is_array($notice)) return null;
        delete_transient($key);
        return array(
            'message' => (string) ($notice['message'] ?? ''),
            'error' => !empty($notice['error']),
        );
    }

    private static function forbidden(): never {
        self::redirect('You do not have the authority to open that record.', true);
    }

    private static function redirect(string $message, bool $error = false): never {
        set_transient(
            'dzn_academy_notice_' . get_current_user_id(),
            array('message' => $message, 'error' => $error),
            120
        );
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE));
        exit;
    }
}
