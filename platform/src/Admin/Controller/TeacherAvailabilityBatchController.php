<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Core\Application\TeacherAvailabilityService;

/**
 * One guarded endpoint for the administrator weekly-availability editor.
 *
 * The workspace previously added a single window per submit, which reloaded the
 * page once per window per instrument and dropped the operator at the top of a
 * very long record. This endpoint accepts the whole week in one request, keeps
 * the write atomic in TeacherAvailabilityService, and returns to the availability
 * section itself instead of the top of the page.
 *
 * Order is deliberate: capability, nonce, input normalisation, then the canonical
 * service. Failure messages name the actual reason (overlap, step, ordering) so
 * an operator never has to guess what the system refused.
 */
final class TeacherAvailabilityBatchController {
    public const ACTION = 'dzn_teacher_availability_batch';

    public static function register(): void {
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handle'));
    }

    public static function handle(): void {
        if (!current_user_can('dzn_manage_teacher_availability')) wp_die('Forbidden', 403);
        check_admin_referer(self::ACTION);
        $post = wp_unslash($_POST);
        $teacherId = absint($post['teacher_id'] ?? 0);
        $instrumentId = absint($post['instrument_id'] ?? 0);
        $state = sanitize_key((string) ($post['state'] ?? 'preferred'));
        $copyAll = (string) ($post['all_instruments'] ?? '') === '1';
        if ($teacherId < 1) self::abort('Choose the Teacher whose schedule changes.');
        if ($instrumentId < 1) self::abort('Choose the instrument this schedule belongs to.', $teacherId);
        try {
            $ranges = self::ranges($post['windows'] ?? array());
            $service = new TeacherAvailabilityService();
            $service->replaceWeeklySchedule($teacherId, $instrumentId, $ranges, $state);
            $message = 'Weekly availability saved: ' . number_format_i18n(count($ranges)) . ' window' . (count($ranges) === 1 ? '' : 's') . '.';
            if ($copyAll) {
                // The week is already committed; a copy problem is reported beside
                // it instead of being disguised as a failed save.
                try {
                    $copied = $service->copyScheduleToAllInstruments($teacherId, $instrumentId);
                    $message .= $copied > 0
                        ? ' The same hours were copied to ' . number_format_i18n($copied) . ' other instrument' . ($copied === 1 ? '' : 's') . '.'
                        : ' No other eligible instrument exists, so nothing was copied.';
                } catch (\Throwable $copyError) {
                    $message .= ' ' . self::message($copyError);
                }
            }
            self::redirect($teacherId, $message, false, $instrumentId);
        } catch (\Throwable $error) {
            self::redirect($teacherId, self::message($error), true, $instrumentId);
        }
    }

    /**
     * @return list<array{weekday:int,local_start_time:string,local_end_time:string}>
     */
    private static function ranges(mixed $posted): array {
        if (!is_array($posted)) throw new \InvalidArgumentException('Availability time must be a local wall-clock time');
        $ranges = array();
        foreach ($posted as $row) {
            if (!is_array($row)) continue;
            $weekday = (int) ($row['weekday'] ?? 0);
            $from = trim((string) ($row['from'] ?? ''));
            $to = trim((string) ($row['to'] ?? ''));
            // An untouched blank row is not an error; a half-filled one is.
            if ($from === '' && $to === '') continue;
            if ($from === '' || $to === '') throw new \InvalidArgumentException('Availability time must be a local wall-clock time');
            if ($weekday < 1 || $weekday > 7) throw new \InvalidArgumentException('Availability weekday must be between 1 and 7');
            $ranges[] = array('weekday' => $weekday, 'local_start_time' => $from, 'local_end_time' => $to);
        }
        if (!$ranges) throw new \InvalidArgumentException('Weekly availability requires at least one window');
        return $ranges;
    }

    private static function message(\Throwable $error): string {
        return match ($error->getMessage()) {
            'Weekly availability requires at least one window' => 'Add at least one window before saving, or clear this instrument’s schedule from the Teacher portal.',
            'Availability weekday must be between 1 and 7' => 'Every window needs a weekday.',
            'Availability time must be a local wall-clock time' => 'Enter both a start and an end time for every window.',
            'Availability time must align to 15 minutes' => 'Times must sit on a 15-minute step, for example 09:00 or 09:15.',
            'Availability end must follow start on the same weekday' => 'A window must end after it starts on the same day.',
            'Availability ranges must not overlap on the same weekday' => 'Two windows on the same day overlap. Merge them into one window or remove the duplicate.',
            'Weekly availability must be preferred or requestable' => 'Choose whether these hours are preferred or available on request.',
            'Instrument is not eligible for this Teacher' => 'That instrument is not in this Teacher’s eligible instruments.',
            'Active availability profile required' => 'Record the availability timezone before saving a weekly schedule.',
            'Active Teacher required' => 'This Teacher is not active, so availability cannot change.',
            'No availability exists on the selected instrument' => 'Save at least one window for this instrument before copying it to the others.',
            'No other eligible instrument exists' => 'This Teacher is eligible for one instrument only, so there is nothing to copy.',
            'Availability rule changed concurrently' => 'Another save changed this schedule. Reload the record and try again.',
            default => 'Weekly availability was not saved; every previous window is unchanged.',
        };
    }

    private static function abort(string $message, int $teacherId = 0): never {
        self::redirect($teacherId, $message, true);
    }

    private static function redirect(int $teacherId, string $message, bool $error, int $instrumentId = 0): never {
        $args = array(
            'page' => 'dzn-teachers-menu',
            'dzn_availability_notice' => $message,
            'dzn_availability_error' => $error ? '1' : '0',
        );
        if ($teacherId > 0) $args['id'] = $teacherId;
        if ($instrumentId > 0) $args['dzn_availability_instrument'] = $instrumentId;
        // Returning to the section keeps the operator where they were working;
        // this is the fix for the page jumping to the top on every save.
        $url = add_query_arg($args, admin_url('admin.php')) . '#teacher-availability';
        nocache_headers();
        if (wp_safe_redirect($url)) exit;
        wp_die(esc_html($message), 'Delnavazan', array('response' => $error ? 400 : 200, 'back_link' => true));
    }
}
