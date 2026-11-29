<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * The single Academy clock every admin surface reads.
 *
 * A saved Academy timezone policy is authoritative. An option that was never saved,
 * or a stored zone that is not a valid IANA identifier, must not silently become the
 * policy's `Asia/Tehran` default, so the site timezone is the fallback and UTC is the
 * last resort. Resolving through one place keeps the Overview class rows, the coverage
 * clock and their "today" classification on the same clock.
 */
final class AcademyClock {
    private static ?string $identifier = null;
    /** Whether the resolved zone came from the recorded policy rather than the site fallback. */
    private static ?bool $recorded = null;

    /** One option read per request. */
    public static function identifier(): string {
        if (self::$identifier !== null) return self::$identifier;
        $resolved = '';
        $recorded = false;
        if (function_exists('get_option') && class_exists(BookingAvailabilityPolicy::class)) {
            $stored = get_option(BookingAvailabilityPolicy::OPTION, array());
            $zone = is_array($stored) ? trim((string) ($stored['academy_timezone'] ?? '')) : '';
            if (self::valid($zone)) { $resolved = $zone; $recorded = true; }
        }
        if ($resolved === '' && function_exists('wp_timezone_string')) {
            $zone = trim((string) wp_timezone_string());
            if (self::valid($zone)) $resolved = $zone;
        }
        self::$recorded = $recorded;
        return self::$identifier = $resolved !== '' ? $resolved : 'UTC';
    }

    /** True only when the Academy zone is recorded in its own policy, not inherited from WordPress. */
    public static function recorded(): bool {
        self::identifier();
        return self::$recorded === true;
    }

    public static function timezone(): \DateTimeZone {
        try {
            return new \DateTimeZone(self::identifier());
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

    /** Test seam: forget the resolved zone so a changed option is re-read. */
    public static function reset(): void {
        self::$identifier = null;
        self::$recorded = null;
    }

    private static function valid(string $zone): bool {
        if ($zone === '') return false;
        try {
            new \DateTimeZone($zone);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
