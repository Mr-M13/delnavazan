<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Core\Application\NotificationSupport;

require_once __DIR__ . '/../../../Core/Application/NotificationSupport.php';

/**
 * Pure scheduling mathematics for rule-engine deliveries.
 *
 * Three delivery modes, one quiet-hour policy and a reference-time recalculation path:
 *  - immediate: the instant the event was observed;
 *  - delayed:   observed instant + fixed seconds;
 *  - reference: an allowlisted payload fact holding an absolute UTC instant, plus a signed offset
 *               (negative offsets implement "T-24h before the lesson"). The stored `reference_field`
 *               is what the reconciliation service re-reads when the underlying record changes, so
 *               a rescheduled lesson moves its pending reminder instead of leaving a stale one.
 *
 * Quiet hours compare against the recipient's own timezone and defer a would-be send to the end of
 * the quiet window. All instants are validated through NotificationSupport's strict datetime domain;
 * an invalid configuration returns the error reason instead of inventing a time.
 */
final class NotificationRuleScheduler {
    /** @return array{ok:bool,scheduled_for?:string,error?:string,reference_field?:string} */
    public static function resolve(array $schedule, array $facts, string $observedAtUtc, string $recipientTimezone): array {
        $mode = (string) ($schedule['mode'] ?? 'immediate');
        if (!in_array($mode, array('immediate', 'delayed', 'reference'), true)) {
            return array('ok' => false, 'error' => 'schedule_mode_invalid');
        }
        $observed = NotificationSupport::seconds($observedAtUtc);
        if ($observed === null) return array('ok' => false, 'error' => 'observed_instant_invalid');

        switch ($mode) {
            case 'immediate':
                $instant = $observed;
                break;
            case 'delayed':
                $seconds = (int) ($schedule['seconds'] ?? 0);
                if ($seconds < 0 || $seconds > 31622400) return array('ok' => false, 'error' => 'delayed_seconds_out_of_range'); // ≤ 366 days
                $instant = $observed + $seconds;
                break;
            case 'reference':
                $field = (string) ($schedule['reference_field'] ?? '');
                if ($field === '' || !array_key_exists($field, $facts)) return array('ok' => false, 'error' => 'reference_field_missing');
                $reference = NotificationSupport::seconds((string) $facts[$field]);
                if ($reference === null) return array('ok' => false, 'error' => 'reference_instant_invalid');
                $offset = (int) ($schedule['offset_seconds'] ?? 0);
                if ($offset < -31622400 || $offset > 31622400) return array('ok' => false, 'error' => 'offset_seconds_out_of_range');
                $instant = $reference + $offset;
                break;
        }

        $out = array('ok' => true, 'scheduled_for' => NotificationSupport::instant($instant));
        if ($mode === 'reference') $out['reference_field'] = $field;

        $quiet = (array) ($schedule['quiet_hours'] ?? array());
        if (!empty($quiet['enabled'])) {
            $start = (string) ($quiet['start'] ?? '');
            $end = (string) ($quiet['end'] ?? '');
            if (!NotificationSupport::canonicalTime($start) || !NotificationSupport::canonicalTime($end)) {
                return array('ok' => false, 'error' => 'quiet_hours_invalid');
            }
            if ($start === $end) return array('ok' => false, 'error' => 'quiet_hours_zero_window');
            $instant = self::applyQuietHours($instant, $start, $end, $recipientTimezone);
            $out['scheduled_for'] = NotificationSupport::instant($instant);
        }
        return $out;
    }

    /**
     * Defer an instant that falls inside the quiet window to the window's end, in the recipient's
     * timezone. Overnight windows (start > end) are handled as a single wrap-around interval.
     */
    private static function applyQuietHours(int $instant, string $start, string $end, string $timezone): int {
        $tz = self::validTimezone($timezone);
        $local = NotificationSupport::utcToLocal($tz, NotificationSupport::instant($instant));
        if ($local === null) return $instant;
        $nowSeconds = NotificationSupport::timeOfDaySeconds($local['time']);
        $startSeconds = NotificationSupport::timeOfDaySeconds($start);
        $endSeconds = NotificationSupport::timeOfDaySeconds($end);
        if ($nowSeconds === null || $startSeconds === null || $endSeconds === null) return $instant;
        $inside = $startSeconds < $endSeconds
            ? ($nowSeconds >= $startSeconds && $nowSeconds < $endSeconds)
            : ($nowSeconds >= $startSeconds || $nowSeconds < $endSeconds);
        if (!$inside) return $instant;
        // Defer to the quiet window's end on the same local day (a window ending at 00:00 wraps to tomorrow).
        $deferred = NotificationSupport::localToUtc($tz, $local['date'], NotificationSupport::instant($endSeconds) !== null ? self::hm($end) : '00:00');
        if ($deferred === null) return $instant;
        $deferredSeconds = NotificationSupport::seconds($deferred);
        if ($deferredSeconds === null) return $instant;
        if ($deferredSeconds <= $instant) $deferredSeconds += 86400; // end at 00:00 → next day
        return $deferredSeconds;
    }

    private static function hm(string $hhmm): string {
        $parts = explode(':', $hhmm);
        return str_pad((string) ((int) ($parts[0] ?? 0) % 24), 2, '0', STR_PAD_LEFT) . ':' . str_pad((string) ((int) ($parts[1] ?? 0) % 60), 2, '0', STR_PAD_LEFT);
    }

    /** Canonical timezone validation: PHP's own tz database, matching the reschedule service pattern. */
    public static function validTimezone(string $timezone): string {
        $timezone = trim($timezone);
        if ($timezone !== '' && function_exists('timezone_identifiers_list')
            && in_array($timezone, timezone_identifiers_list(), true)) {
            return $timezone;
        }
        return 'UTC';
    }

    /** Validate a decoded schedule configuration for authoring. @return array{ok:bool,errors:string[]} */
    public static function validate(array $schedule, array $allowedReferenceFields): array {
        $errors = array();
        $mode = (string) ($schedule['mode'] ?? '');
        if (!in_array($mode, array('immediate', 'delayed', 'reference'), true)) {
            $errors[] = 'mode must be immediate, delayed or reference';
            return array('ok' => false, 'errors' => $errors);
        }
        if ($mode === 'delayed' && (!is_int($schedule['seconds'] ?? null) || $schedule['seconds'] < 0)) {
            $errors[] = 'delayed mode requires a non-negative integer seconds';
        }
        if ($mode === 'reference') {
            $field = (string) ($schedule['reference_field'] ?? '');
            if ($field === '' || !in_array($field, $allowedReferenceFields, true)) {
                $errors[] = 'reference mode requires a reference_field from the event contract';
            }
            if (isset($schedule['offset_seconds']) && !is_int($schedule['offset_seconds'])) {
                $errors[] = 'offset_seconds must be an integer';
            }
        }
        $quiet = (array) ($schedule['quiet_hours'] ?? array());
        if (!empty($quiet['enabled'])) {
            $start = (string) ($quiet['start'] ?? '');
            $end = (string) ($quiet['end'] ?? '');
            if (!NotificationSupport::canonicalTime($start)) $errors[] = 'quiet_hours.start must be HH:MM (24h)';
            if (!NotificationSupport::canonicalTime($end)) $errors[] = 'quiet_hours.end must be HH:MM (24h)';
            if ($start !== '' && $start === $end) $errors[] = 'quiet_hours start and end must differ';
        }
        return array('ok' => $errors === array(), 'errors' => $errors);
    }
}
