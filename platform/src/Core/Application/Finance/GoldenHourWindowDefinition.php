<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * One validated golden-hour window definition.
 *
 * A committed golden-hour detail records the window definitions the bonus was calculated from. That
 * record is the only authority a later correction may recalculate against, so it must be read back
 * exactly and never re-invented: the migration that introduced the detail table derived the
 * definition from legacy scalar fields, and an incomplete legacy record leaves a blank start or
 * finish.
 *
 * A blank or unreadable definition is not "no bonus". Every reader therefore validates the stored
 * shape here, and an unreadable definition is refused with one controlled code that names the policy
 * version and the window. It is never a raw date-parsing error and never a silent zero. The pay
 * calculator, the Teacher projection, the pay presentation and the migration repair all read the
 * same shape from this class, so their intervals cannot diverge.
 */
final class GoldenHourWindowDefinition {
    /** The declared refusal code an unreadable stored definition raises. */
    public const REFUSAL_CODE = 'golden_hour_window_definition_invalid';

    /**
     * Validate one window definition and return its canonical shape.
     *
     * @param mixed $definition The stored or computed definition.
     * @param string $policyLabel The policy version the window belongs to, named by a refusal.
     * @param int $position Zero-based position of the window inside its definition list.
     * @param string $defaultTimezone The caller's window timezone, used when the definition omits it.
     * @return array{source:string,timezone:string,weekdays:list<int>,start:string,end:string,bonus_basis_points:int}
     * @throws FinanceRefusalException when the definition is blank, malformed or an invalid range.
     */
    public static function normalize(mixed $definition, string $policyLabel, int $position, string $defaultTimezone = ''): array {
        $inspected = self::inspect($definition, $defaultTimezone);
        if ($inspected['problem'] !== null) throw self::refusal($policyLabel, $position, $definition, $inspected['problem']);
        return $inspected['window'];
    }

    /**
     * Validate a stored definition list. A genuinely empty list means "this policy paid no window",
     * while a missing list means the record cannot be read and is refused.
     *
     * @return list<array{source:string,timezone:string,weekdays:list<int>,start:string,end:string,bonus_basis_points:int}>
     * @throws FinanceRefusalException
     */
    public static function normalizeList(mixed $definitions, string $policyLabel, string $defaultTimezone = ''): array {
        if ($definitions === null) throw self::refusal($policyLabel, 0, null, 'definition_missing');
        if (!is_array($definitions)) throw self::refusal($policyLabel, 0, $definitions, 'definition_list_invalid');
        $windows = array();
        foreach (array_values($definitions) as $position => $definition) {
            $windows[] = self::normalize($definition, $policyLabel, (int) $position, $defaultTimezone);
        }
        return $windows;
    }

    /** Whether one definition is a complete, valid window. Never throws. */
    public static function complete(mixed $definition, string $defaultTimezone = ''): bool {
        return self::inspect($definition, $defaultTimezone)['problem'] === null;
    }

    /**
     * Reconstruct definitions deterministically from an already recorded legacy breakdown, or null.
     *
     * The migration that moved legacy lesson-level records wrote the legacy window start, finish and
     * weekdays into the breakdown. Those exact values are the only thing that can be restored: when a
     * group carries no readable start, finish, weekday or timezone this returns null so the caller
     * reports the row for operator correction instead of inventing a window.
     *
     * @return list<array{source:string,timezone:string,weekdays:list<int>,start:string,end:string,bonus_basis_points:int}>|null
     */
    public static function fromBreakdown(mixed $breakdown, string $source, string $timezone): ?array {
        if (!is_array($breakdown) || $breakdown === array()) return null;
        $windows = array();
        foreach ($breakdown as $group) {
            if (!is_array($group)) return null;
            $basisPoints = (int) ($group['basis_points'] ?? 0);
            if ($basisPoints <= 0) continue;
            $candidate = array(
                'source' => $source,
                'timezone' => $timezone,
                'weekdays' => array_values(array_map('intval', (array) ($group['weekdays'] ?? array()))),
                'start' => is_string($group['window_start'] ?? null) ? $group['window_start'] : '',
                'end' => is_string($group['window_end'] ?? null) ? $group['window_end'] : '',
                'bonus_basis_points' => $basisPoints,
            );
            // A partial reconstruction is not a repair. Leave the row reported instead.
            if (!self::complete($candidate)) return null;
            $windows[] = $candidate;
        }
        return $windows === array() ? null : $windows;
    }

    /** A local clock time (`HH:MM`, optionally `24:00` for a day end). */
    public static function time(string $value, bool $allowDayEnd = false): bool {
        if ($allowDayEnd && $value === '24:00') return true;
        return preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value) === 1;
    }

    /** Whether the value is one of the installed IANA timezone identifiers. */
    public static function timezone(string $value): bool {
        return $value !== '' && in_array($value, timezone_identifiers_list(), true);
    }

    /** Minutes after local midnight for a validated clock time. */
    private static function minutes(string $value): int {
        $hour = (int) substr($value, 0, 2);
        return ($hour * 60) + (int) substr($value, 3, 2);
    }

    /**
     * @return array{problem:?string,window:array{source:string,timezone:string,weekdays:list<int>,start:string,end:string,bonus_basis_points:int}}
     */
    private static function inspect(mixed $definition, string $defaultTimezone): array {
        $empty = array('source' => '', 'timezone' => $defaultTimezone, 'weekdays' => array(), 'start' => '', 'end' => '', 'bonus_basis_points' => 0);
        if (!is_array($definition)) return array('problem' => 'definition_not_a_window', 'window' => $empty);
        $start = is_string($definition['start'] ?? null) ? trim($definition['start']) : '';
        $end = is_string($definition['end'] ?? null) ? trim($definition['end']) : '';
        $timezone = is_string($definition['timezone'] ?? null) ? trim($definition['timezone']) : '';
        if ($timezone === '') $timezone = $defaultTimezone;
        $weekdays = array_values(array_unique(array_map('intval', (array) ($definition['weekdays'] ?? array()))));
        sort($weekdays, SORT_NUMERIC);
        $basisPoints = $definition['bonus_basis_points'] ?? 0;
        $basisPoints = is_numeric($basisPoints) ? (int) $basisPoints : -1;
        $source = is_string($definition['source'] ?? null) ? trim($definition['source']) : '';
        $window = array('source' => $source, 'timezone' => $timezone, 'weekdays' => $weekdays, 'start' => $start, 'end' => $end, 'bonus_basis_points' => $basisPoints);
        if ($start === '') return array('problem' => 'start_missing', 'window' => $window);
        if ($end === '') return array('problem' => 'end_missing', 'window' => $window);
        if (!self::time($start, false)) return array('problem' => 'start_not_a_local_time', 'window' => $window);
        if (!self::time($end, true)) return array('problem' => 'end_not_a_local_time', 'window' => $window);
        // A finish at or before the start is an overnight window, but an identical start and finish is
        // a zero-length window no policy editor can express, so it is unreadable rather than empty.
        if (self::minutes($start) === self::minutes($end)) return array('problem' => 'zero_length_window', 'window' => $window);
        if ($weekdays === array()) return array('problem' => 'weekdays_missing', 'window' => $window);
        foreach ($weekdays as $weekday) if ($weekday < 1 || $weekday > 7) return array('problem' => 'weekday_out_of_range', 'window' => $window);
        if (!self::timezone($timezone)) return array('problem' => 'timezone_invalid', 'window' => $window);
        if ($basisPoints < 0 || $basisPoints > GoldenHourRule::MAX_BONUS_BASIS_POINTS) return array('problem' => 'percentage_out_of_range', 'window' => $window);
        return array('problem' => null, 'window' => $window);
    }

    /** The refused definition's identity, with a blank value made visible rather than omitted. */
    private static function shape(mixed $definition): string {
        if (!is_array($definition)) return 'not-a-window';
        $value = static fn(mixed $raw): string => is_string($raw) && $raw !== '' ? '"' . $raw . '"' : '<blank>';
        $weekdays = implode(',', array_map('intval', (array) ($definition['weekdays'] ?? array())));
        return 'start=' . $value($definition['start'] ?? null)
            . ' end=' . $value($definition['end'] ?? null)
            . ' weekdays=' . ($weekdays === '' ? '<blank>' : $weekdays)
            . ' timezone=' . $value($definition['timezone'] ?? null);
    }

    private static function refusal(string $policyLabel, int $position, mixed $definition, string $problem): FinanceRefusalException {
        $label = trim($policyLabel) === '' ? 'policy' : trim($policyLabel);
        $shape = self::shape($definition);
        return new FinanceRefusalException(
            'golden_hour_window_definition_invalid',
            'Golden-hour ' . $label . ', window ' . ($position + 1) . ' (' . $shape . ') is not a readable window (' . $problem . '); correct the recorded policy before this bonus is calculated.',
            array('policy' => $label, 'window' => $position + 1, 'shape' => $shape, 'problem' => $problem)
        );
    }
}
