<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Core\Support\CalendarPreference;

require_once __DIR__ . '/../../../Core/Support/CalendarPreference.php';
require_once __DIR__ . '/NotificationRuleDispatchWorker.php';
require_once __DIR__ . '/NotificationRuleEventPublisher.php';
require_once __DIR__ . '/NotificationRuleEngine.php';

/**
 * Registration point for the rule engine's runtime seams:
 *  - the two-minute dispatch cron,
 *  - the booking-confirmed publisher bridge (first cutover candidate),
 *  - a generic `dzn_notification_rule_publish` action any domain service can fire.
 *
 * The payload for the generic action is `{event, subject_kind, subject_id, facts, idempotency_key}`;
 * unknown events are dropped by the publisher, so a stray publish is always safe.
 */
final class NotificationRuleBootstrap {
    public static function register(): void {
        // Booking confirmation: the projection service emits (delivery_id, confirmation_id)
        // after commit. Re-read the authoritative confirmation/delivery/student/course facts
        // instead of trusting hook argument names or caller-supplied facts.
        add_action('dzn_booking_confirmed', array(self::class, 'onBookingConfirmed'), 10, 2);

        // Generic publishing bridge for every other call site.
        add_action('dzn_notification_rule_publish', function (string $eventKey, array $payload, string $idempotencyKey): void {
            $subjectKind = (string) ($payload['subject_kind'] ?? '');
            $subjectId = (int) ($payload['subject_id'] ?? 0);
            NotificationRuleEventPublisher::dispatch($eventKey, $subjectKind, $subjectId, $payload, $idempotencyKey, false);
        }, 10, 3);

        require_once __DIR__ . '/NotificationRulePublisherListeners.php';
        NotificationRulePublisherListeners::register();
    }

    /** `dzn_booking_confirmed` listener: emitted arguments are delivery id and confirmation id. */
    public static function onBookingConfirmed(int $deliveryId, int $confirmationId): void {
        if ($deliveryId < 1 || $confirmationId < 1) return;
        try {
            $facts = self::bookingConfirmedFacts($deliveryId, $confirmationId);
            if ($facts === null) return;
            NotificationRuleEventPublisher::dispatch(
                'booking.confirmed.student',
                'booking',
                $confirmationId,
                $facts,
                'booking_confirmed:' . $confirmationId,
                false
            );
        } catch (\Throwable $error) {
            if (function_exists('do_action')) {
                do_action('dzn_notification_rule_publish_failed', 'booking.confirmed.student', (string) $error->getMessage());
            }
        }
    }

    /**
     * Load the confirmed booking's authoritative facts and complete copy variables.
     *
     * @return array<string,mixed>|null
     */
    private static function bookingConfirmedFacts(int $deliveryId, int $confirmationId): ?array {
        global $wpdb;
        if (!is_object($wpdb)) return null;
        $p = $wpdb->prefix . 'dzn_';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT c.id AS confirmation_id, c.state AS confirmation_state,
                    c.starts_at_utc, c.ends_at_utc, c.schedule_timezone,
                    d.id AS delivery_id, r.id AS booking_request_id, r.student_id,
                    r.selected_intro_course_id AS course_id, r.requested_instrument_id,
                    s.display_name AS student_name, s.timezone AS student_timezone,
                    s.calendar_preference AS student_calendar,
                    cs.full_name AS contact_full_name,
                    t.display_name AS teacher_name, t.english_name AS teacher_name_en,
                    t.persian_name AS teacher_name_fa,
                    cr.name_fa AS course_name, cr.name_en AS course_name_en,
                    inst.name_fa AS instrument_name_fa, inst.name_en AS instrument_name_en,
                    req_inst.name_fa AS requested_instrument_name_fa,
                    req_inst.name_en AS requested_instrument_name_en
               FROM {$p}booking_request_confirmations c
               INNER JOIN {$p}booking_request_teacher_deliveries d ON d.id = c.delivery_id
               INNER JOIN {$p}booking_requests r ON r.id = c.booking_request_id
               INNER JOIN {$p}teachers t ON t.id = c.teacher_id
               LEFT JOIN {$p}students s ON s.id = r.student_id
               LEFT JOIN {$p}booking_request_contact_snapshots cs
                      ON cs.booking_request_id = r.id AND cs.snapshot_sequence = 1
               LEFT JOIN {$p}courses cr ON cr.id = r.selected_intro_course_id
               LEFT JOIN {$p}instruments inst ON inst.id = cr.instrument_id
               LEFT JOIN {$p}instruments req_inst ON req_inst.id = r.requested_instrument_id
              WHERE c.id = %d AND c.delivery_id = %d
                AND d.booking_request_id = c.booking_request_id LIMIT 1",
            $confirmationId,
            $deliveryId
        ));
        if (!is_object($row) || (string) ($row->confirmation_state ?? '') !== 'confirmed') return null;
        $studentId = (int) ($row->student_id ?? 0);
        if ($studentId < 1) return null;

        $course = self::label($row->course_name ?? '', $row->course_name_en ?? '');
        $instrument = self::label($row->instrument_name_fa ?? '', $row->instrument_name_en ?? '');
        if ($instrument === '') {
            $instrument = self::label($row->requested_instrument_name_fa ?? '', $row->requested_instrument_name_en ?? '');
        }
        if ($course === '') $course = $instrument;
        $name = self::label($row->student_name ?? '', $row->contact_full_name ?? '');
        if ($name === '') $name = 'هنرجو';
        $teacher = self::label($row->teacher_name ?? '', $row->teacher_name_en ?? '', $row->teacher_name_fa ?? '');
        $timezone = (string) ($row->student_timezone ?? '');
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = (string) ($row->schedule_timezone ?? 'UTC');
        }
        if (!in_array($timezone, timezone_identifiers_list(), true)) $timezone = 'UTC';
        $when = self::formatWhen(
            (string) ($row->starts_at_utc ?? ''),
            (string) ($row->ends_at_utc ?? ''),
            $timezone,
            CalendarPreference::resolve($row->student_calendar ?? '')
        );
        if ($when === '') $when = trim((string) ($row->starts_at_utc ?? '') . ' ' . $timezone);

        return array(
            'student_id' => $studentId,
            'start_at' => (string) ($row->starts_at_utc ?? ''),
            'course' => $course,
            'instrument' => $instrument,
            'name' => $name,
            'teacher' => $teacher,
            'when' => $when,
            'portal_url' => function_exists('home_url') ? home_url('/student-portal/') : '',
        );
    }

    private static function label(...$values): string {
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '') return $value;
        }
        return '';
    }

    private static function formatWhen(string $startsAtUtc, string $endsAtUtc, string $timezone, string $calendar): string {
        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
            $timezone = 'UTC';
        }
        try {
            $start = (new \DateTimeImmutable($startsAtUtc, new \DateTimeZone('UTC')))->setTimezone($zone);
            $end = (new \DateTimeImmutable($endsAtUtc, new \DateTimeZone('UTC')))->setTimezone($zone);
        } catch (\Throwable) {
            return trim($startsAtUtc . ' ' . $timezone);
        }
        if ($calendar === 'persian' && class_exists('IntlCalendar')) {
            try {
                $persian = \IntlCalendar::createInstance($zone, '@calendar=persian');
                $persian->setTime($start->getTimestamp() * 1000);
                $months = array(1 => 'فروردین', 2 => 'اردیبهشت', 3 => 'خرداد', 4 => 'تیر', 5 => 'مرداد', 6 => 'شهریور', 7 => 'مهر', 8 => 'آبان', 9 => 'آذر', 10 => 'دی', 11 => 'بهمن', 12 => 'اسفند');
                $weekdays = array(1 => 'یکشنبه', 2 => 'دوشنبه', 3 => 'سه‌شنبه', 4 => 'چهارشنبه', 5 => 'پنجشنبه', 6 => 'جمعه', 7 => 'شنبه');
                $digits = static fn($value): string => strtr((string) $value, array('0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'));
                $month = (int) $persian->get(\IntlCalendar::FIELD_MONTH) + 1;
                $weekday = (int) $persian->get(\IntlCalendar::FIELD_DAY_OF_WEEK);
                return ($weekdays[$weekday] ?? '') . ' ' . $digits((int) $persian->get(\IntlCalendar::FIELD_DAY_OF_MONTH)) . ' ' . ($months[$month] ?? '') . ' ' . $digits((int) $persian->get(\IntlCalendar::FIELD_YEAR)) . '، ساعت ' . $digits($start->format('H:i')) . ' تا ' . $digits($end->format('H:i')) . ' به وقت ' . $timezone;
            } catch (\Throwable) {
            }
        }
        return $start->format('l j F Y, H:i') . '–' . $end->format('H:i') . ' ' . $timezone;
    }
}
