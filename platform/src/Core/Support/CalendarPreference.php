<?php
namespace Delnavazan\Platform\Core\Support;

/**
 * The single calendar rule for every recipient-facing date.
 *
 * A recipient sees the Persian (Jalali) calendar only when they explicitly selected it. `auto`, a
 * blank value, an unknown value or a missing Student row follows the portal's Gregorian
 * presentation, exactly like the Theme profile control ("Automatic (Gregorian)") and the portal's
 * own date rendering. Locale never changes the calendar; a Persian-speaking reader with `auto`
 * still sees Gregorian dates, and timezone is applied independently by the caller.
 */
final class CalendarPreference {
    public static function resolve(mixed $preference): string {
        return strtolower(trim((string) $preference)) === 'persian' ? 'persian' : 'gregorian';
    }
}
