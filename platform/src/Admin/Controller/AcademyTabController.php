<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\View\AcademyTabView;
use Delnavazan\Platform\Core\Application\AcademyIntroCommandService;
use Delnavazan\Platform\Core\Application\AcademyTabReadService;

/**
 * The Academy tab: the joined introduction and enrolment ledger.
 *
 * The three booked-introduction commands are total-override operator decisions:
 * Cancel, Reschedule and Allocate. Each command re-reads and locks its records,
 * writes the normal workflow records in the background, and returns to this tab.
 * It never hands the operator to another screen.
 */
final class AcademyTabController {
    public const PAGE = 'dzn-academy';
    public const ACTION = 'dzn_academy_row_action';
    public const CAP = Menu::ENROLMENT_WORKSPACE_CAP;

    /** Operator sentences for Academy command refusals that can reach this controller. */
    private const REFUSAL_SENTENCES = array(
        'intro_lesson_not_allocatable' => 'Only a confirmed or active introduction can be allocated to another Teacher.',
        'intro_allocation_audit_write_failed' => 'The allocation evidence could not be saved, so the Teacher allocation was not completed.',
    );

    public static function register(): void {
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handlePost'));
    }

    public static function screen(): void {
        if (!current_user_can(self::CAP)) {
            wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        }
        $read = new AcademyTabReadService();
        $canCancel = AcademyIntroCommandService::canCancel();
        $canOverride = AcademyIntroCommandService::canOverride();
        AcademyTabView::render(
            $read->canReadIntros() ? $read->intros() : null,
            $read->canReadEnrolments() ? $read->enrolments() : null,
            self::notice(),
            $canOverride ? AcademyIntroCommandService::activeTeachers() : array(),
            $canCancel,
            $canOverride
        );
    }

    /** One authenticated operator command. Every record id is re-read and locked server-side. */
    public static function handlePost(): void {
        if (!current_user_can(self::CAP)) {
            wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        }
        check_admin_referer(self::ACTION);

        $operation = sanitize_key((string) ($_POST['operation'] ?? ''));
        $requestId = absint($_POST['request_id'] ?? 0);
        $confirmationId = absint($_POST['confirmation_id'] ?? 0);
        $confirmationVersion = absint($_POST['confirmation_version'] ?? 0);
        if ($requestId < 1 || $confirmationId < 1 || $confirmationVersion < 1) {
            self::redirect('Choose a booked introduction first.');
        }

        $commands = new AcademyIntroCommandService();
        try {
            if ($operation === 'cancel_intro') {
                $result = $commands->cancel($requestId, $confirmationId, $confirmationVersion);
            } elseif ($operation === 'reschedule_intro') {
                $result = $commands->reschedule(
                    $requestId,
                    $confirmationId,
                    $confirmationVersion,
                    sanitize_text_field((string) ($_POST['local_date'] ?? '')),
                    sanitize_text_field((string) ($_POST['local_time'] ?? '')),
                    sanitize_text_field((string) ($_POST['timezone'] ?? ''))
                );
            } elseif ($operation === 'allocate_intro') {
                $result = $commands->allocate($requestId, absint($_POST['teacher_id'] ?? 0), $confirmationId, $confirmationVersion);
            } else {
                self::redirect('That introduction action is not available.');
            }
        } catch (\InvalidArgumentException | \RuntimeException $error) {
            self::redirect(self::sentence($error->getMessage()), true);
        } catch (\Throwable) {
            self::redirect('The introduction action could not be completed. Please retry.', true);
        }

        self::redirect((string) ($result['message'] ?? 'The introduction was updated.'));
    }

    /** Turn a domain refusal code into one operator sentence without leaking internals. */
    private static function sentence(string $code): string {
        $code = trim($code);
        if ($code === '') return 'The introduction action was refused.';
        if (isset(self::REFUSAL_SENTENCES[$code])) return self::REFUSAL_SENTENCES[$code];
        if (str_contains($code, ' ')) return $code;
        $words = str_replace(array('_', '-'), ' ', $code);
        return ucfirst($words) . '.';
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
