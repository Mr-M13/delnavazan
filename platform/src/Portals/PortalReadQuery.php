<?php
namespace Delnavazan\Platform\Portals;

/**
 * Gate for one read statement on a portal projection.
 *
 * `$wpdb::$last_error` is cleared by the next successful statement, so the check must run before
 * any further query — including the denial audit, which runs its own `SHOW TABLES` and `INSERT`.
 * Without it a failed projection SELECT looks like a missing row and is quietly skipped, hiding a
 * database outage behind an apparently healthy portal.
 */
final class PortalReadQuery {
    /** Runs one read and returns its value only when the statement did not fail. */
    public static function guard(callable $read): mixed {
        $value = $read();
        self::assertClean();
        return $value;
    }

    /** Refuses to continue on a read that left a database error behind. */
    public static function assertClean(): void {
        global $wpdb;
        if (isset($wpdb) && (string) ($wpdb->last_error ?? '') !== '') throw new PortalReadFailure();
    }
}
