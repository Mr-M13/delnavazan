<?php
namespace Delnavazan\Platform\Portals;

use Delnavazan\Platform\Core\Application\PostIntroContinuationService;

/** Student-owned "Complete Payment / Confirm Enrolment" endpoint. */
final class PostIntroContinuationController {
    public const ACTION = 'dzn_post_intro_continue';

    public static function register(): void {
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handle'));
    }

    public static function handle(): void {
        check_admin_referer(self::ACTION);
        $uid = sanitize_text_field((string) ($_POST['preparation_uid'] ?? ''));
        $attested = (string) ($_POST['adult_attested'] ?? '') === '1';
        $planKind = sanitize_key((string) ($_POST['plan_kind'] ?? ''));
        $quoteToken = strtolower(sanitize_text_field((string) ($_POST['quote_token'] ?? '')));
        $instalmentsOptIn = (string) ($_POST['instalments_opt_in'] ?? '') === '1';
        // The Student submits the code only. The canonical promotion authority re-reads every
        // amount and eligibility fact from the issued offer; the raw code is never logged.
        $promotionCode = mb_substr(sanitize_text_field((string) ($_POST['promotion_code'] ?? '')), 0, 64, 'UTF-8');
        try {
            if (!preg_match('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/D', $uid)) throw new \InvalidArgumentException('post_intro_invitation_not_found');
            $result = (new PostIntroContinuationService())->continue($uid, $attested, $planKind, $quoteToken, $instalmentsOptIn, $promotionCode);
            if (!empty($result['redirect_url'])) {
                wp_redirect((string) $result['redirect_url'], 303);
                exit;
            }
            $status = (string) $result['state'];
            if ($status === 'checkout_pending' && !empty($result['message'])) $status = (string) $result['message'];
            self::redirect($status);
        } catch (\Throwable $error) {
            $message = trim($error->getMessage());
            // A retryable refusal now carries the rule that stopped it. Keep that rule as a short
            // reference beside the notice: the generic copy stays calm, and the cause is visible.
            $reference = '';
            if (str_starts_with($message, 'post_intro_retryable:')) {
                $reference = sanitize_key(substr($message, strlen('post_intro_retryable:')));
            }
            self::redirect(self::safeStatus($error), $reference);
        }
    }

    private static function safeStatus(\Throwable $error): string {
        $message = trim($error->getMessage());
        if (str_starts_with($message, 'post_intro_retryable')) return 'post_intro_retryable';
        return match ($message) {
            'adult_attestation_required', 'guardian_required', 'post_intro_invitation_expired',
            'post_intro_invitation_not_found', 'post_intro_invitation_not_ready', 'checkout_temporarily_unavailable',
            'post_intro_retryable', 'checkout_pending', 'payment_received', 'activated', 'plan_choice_conflict', 'plan_quote_stale',
            'plan_quote_required', 'plan_unavailable', 'plan_selection_in_progress', 'plan_change_unavailable',
            'instalment_due_date_policy_invalid', 'instalment_due_date_schedule_unavailable',
            'post_intro_promotion_invalid', 'post_intro_promotion_already_applied',
            'post_intro_promotion_offer_closed', 'post_intro_promotion_rate_limited',
            'post_intro_promotion_unavailable' => $message,
            // The place hold lapsed with the offer window: the plan can no longer be paid and the
            // Student needs the academy, not a generic failure message.
            'continuation_reservation_expired' => 'post_intro_invitation_expired',
            // The canonical conversion refuses while a pre-canonical (historical) enrolment still
            // exists for the same Student, Course and Teacher. Only the academy can resolve that,
            // so "please try again" would loop the Student forever.
            'legacy_review_required', 'source_integrity_conflict', 'source_not_final' => 'post_intro_academy_review_required',
            default => 'post_intro_unavailable',
        };
    }

    private static function redirect(string $status, string $reference = ''): void {
        // Land the Student on the payments screen, where the plan card and its status notice are
        // the first thing on the page. The portal home would show the notice below the class list.
        $args = array('post_intro_status' => $status);
        if ($reference !== '') $args['post_intro_code'] = $reference;
        $url = add_query_arg($args, home_url('/student-portal/?portal-view=payments'));
        wp_safe_redirect($url, 303);
        exit;
    }
}
