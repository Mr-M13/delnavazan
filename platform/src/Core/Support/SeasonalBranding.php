<?php
namespace Delnavazan\Platform\Core\Support;

/**
 * The reviewed seasonal brand window.
 *
 * The Academy shows its Christmas logo from 1 December through 1 January and
 * returns to the everyday brand at 00:00 on 2 January. The window is evaluated
 * on the site's WordPress timezone, so the public theme logo and the
 * installable app icons switch and revert together without a deploy or a
 * scheduled job.
 *
 * The class deliberately computes the window from a supplied instant when one
 * is given, so tests can prove the boundaries without reading the wall clock.
 */
final class SeasonalBranding {
    public const FALLBACK_TIMEZONE = 'Australia/Sydney';

    public static function isActive(?int $timestamp = null): bool {
        $timestamp = null === $timestamp ? time() : $timestamp;
        $moment = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(self::timezone());
        $month = (int) $moment->format('n');
        $day = (int) $moment->format('j');

        // 1 December through 1 January inclusive; 2 January is the everyday brand.
        return 12 === $month || (1 === $month && 1 === $day);
    }

    private static function timezone(): \DateTimeZone {
        if (function_exists('wp_timezone')) {
            $timezone = wp_timezone();
            if ($timezone instanceof \DateTimeZone) {
                return $timezone;
            }
        }
        return new \DateTimeZone(self::FALLBACK_TIMEZONE);
    }
}
