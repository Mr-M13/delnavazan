<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * One deterministic resolution of a golden-hour wall-clock window on one policy-local date.
 *
 * A window is a wall-clock definition in the policy timezone, so a daylight-saving transition can
 * make a boundary name zero, one or two real instants:
 *
 * - A wall time that exists once resolves to that instant.
 * - A wall time inside the spring-forward gap does not exist, so it resolves to the transition
 *   instant itself. A window that lies entirely inside the gap therefore collapses to a zero-length
 *   interval and pays nothing, instead of being stretched by an invented extra day.
 * - A wall time inside the fall-back fold names two instants, and this resolver deliberately picks
 *   the later (post-transition) occurrence. The repeated hour is therefore anchored exactly once,
 *   and every caller resolves it the same way.
 *
 * The pay calculator, the Teacher projection and the pay presentation all resolve windows through
 * this class, so their intervals cannot diverge.
 */
final class GoldenHourWindowResolver {
    /**
     * Resolve one rule for one policy-local date into real UTC intervals.
     *
     * A finish at or before the start is an overnight window that ends on the following local date,
     * exactly as the policy editor describes it.
     *
     * @return list<array{start:int,end:int}> Half-open UTC intervals in ascending start order.
     */
    public static function forLocalDate(string $localDate, string $start, string $end, \DateTimeZone $zone): array {
        $base = self::midnightUtc($localDate);
        $startMinute = self::minute($start, false);
        $endMinute = self::minute($end, true);
        $endDayOffset = $endMinute <= $startMinute ? 86400 : 0;
        $startUtc = self::resolveWall($base + $startMinute * 60, $zone);
        $endUtc = self::resolveWall($base + $endDayOffset + $endMinute * 60, $zone);
        // A nonexistent window collapses to a point. Never invent a day to make it payable.
        if ($endUtc <= $startUtc) return array();
        return array(array('start' => $startUtc, 'end' => $endUtc));
    }

    /** The naive midnight epoch of a validated local calendar date. */
    private static function midnightUtc(string $localDate): int {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $localDate, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $localDate) throw new \InvalidArgumentException('golden_hour_window_invalid');
        return $date->getTimestamp();
    }

    private static function minute(string $time, bool $allowDayEnd): int {
        if ($allowDayEnd && $time === '24:00') return 1440;
        if (preg_match('/^(?:[01][0-9]|2[0-3]):([0-5][0-9])$/D', $time, $matches) !== 1) throw new \InvalidArgumentException('golden_hour_window_invalid');
        $hour = (int) substr($time, 0, 2);
        return ($hour * 60) + (int) $matches[1];
    }

    /** Map one naive wall-clock epoch to the UTC instant this window semantics assigns it. */
    private static function resolveWall(int $wallEpoch, \DateTimeZone $zone): int {
        $wall = gmdate('Y-m-d H:i:s', $wallEpoch);
        $transitions = $zone->getTransitions($wallEpoch - 172800, $wallEpoch + 172800);
        if (!is_array($transitions) || $transitions === array()) {
            return $wallEpoch - $zone->getOffset(new \DateTimeImmutable('@' . $wallEpoch));
        }
        $offsets = array();
        foreach ($transitions as $transition) $offsets[(int) $transition['offset']] = true;
        $occurrences = array();
        foreach (array_keys($offsets) as $offset) {
            $candidate = $wallEpoch - (int) $offset;
            $local = (new \DateTimeImmutable('@' . $candidate))->setTimezone($zone)->format('Y-m-d H:i:s');
            if ($local === $wall) $occurrences[] = $candidate;
        }
        if ($occurrences !== array()) return max($occurrences); // Fold: the later occurrence, anchored once.
        $count = count($transitions);
        for ($index = 0; $index < $count - 1; $index++) {
            $before = (int) $transitions[$index]['offset'];
            $after = (int) $transitions[$index + 1]['offset'];
            $transition = (int) $transitions[$index + 1]['ts'];
            if ($after <= $before) continue; // A fold repeats a wall time; it never skips one.
            // The skipped wall-clock range is [transition + before, transition + after).
            if ($wallEpoch >= $transition + $before && $wallEpoch < $transition + $after) return $transition;
        }
        // Unreachable with PHP timezone data; keep a deterministic offset-based answer.
        return $wallEpoch - $zone->getOffset(new \DateTimeImmutable('@' . $wallEpoch));
    }
}
