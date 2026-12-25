<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Connection-scoped serialization for one Student's introductory booking closure, continuation,
 * preparation and activation work.
 *
 * Row locks cannot span the independent transactional authorities used by activation, so this
 * named database lock is acquired before any row lock in each of those paths. It is re-entrant
 * within one PHP request (the Academy rebook owns it while its inner cancellation seam runs), so
 * every acquire must have a matching release in a finally block.
 */
final class PostIntroBookingLock {
    private const WAIT_SECONDS = 15;
    /** @var array<int,int> */
    private static array $held = array();

    public static function acquire(int $studentId): int {
        if ($studentId < 1) throw new \RuntimeException('post_intro_booking_locked');
        if ((self::$held[$studentId] ?? 0) > 0) {
            self::$held[$studentId]++;
            return $studentId;
        }
        global $wpdb;
        $name = 'dzn_intro_booking_' . $studentId;
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $name, self::WAIT_SECONDS));
        if ((string) $locked !== '1') throw new \RuntimeException('post_intro_booking_locked');
        self::$held[$studentId] = 1;
        return $studentId;
    }

    public static function release(int $studentId): void {
        if ($studentId < 1 || (self::$held[$studentId] ?? 0) < 1) return;
        self::$held[$studentId]--;
        if (self::$held[$studentId] > 0) return;
        unset(self::$held[$studentId]);
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', 'dzn_intro_booking_' . $studentId));
    }
}
