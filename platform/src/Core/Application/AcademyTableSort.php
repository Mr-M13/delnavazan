<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Allowlisted server-side sorting for the Academy ledgers.
 *
 * Only the column keys named here can reach a comparator. The controller normalises
 * the request, the read service sorts the full result set, and the view renders the
 * matching `aria-sort` state. No request value ever becomes SQL.
 */
final class AcademyTableSort {
    public const INTRO_COLUMNS = array('student', 'intake', 'course', 'instrument', 'teacher', 'booked', 'lapsed', 'term', 'expiry');
    public const COORDINATION_COLUMNS = array('student', 'intake', 'teacher', 'requested', 'urgency');
    public const ENROLMENT_COLUMNS = array('student', 'instrument', 'teacher', 'next_class', 'term', 'term_number', 'class', 'replacement');

    /**
     * @param mixed $key
     * @param mixed $direction
     * @param list<string> $allowed
     * @return array{key:string,direction:string}
     */
    public static function normalise(mixed $key, mixed $direction, array $allowed): array {
        $key = is_string($key) ? strtolower(trim($key)) : '';
        if (!in_array($key, $allowed, true)) $key = '';
        $direction = is_string($direction) ? strtolower(trim($direction)) : '';
        if (!in_array($direction, array('asc', 'desc'), true)) $direction = 'asc';
        return array('key' => $key, 'direction' => $direction);
    }

    /** Date-like columns read most usefully newest-first on the first click. */
    public static function defaultDirection(string $key): string {
        return in_array($key, array('intake', 'booked', 'lapsed', 'next_class'), true) ? 'desc' : 'asc';
    }

    public static function nextDirection(string $key, string $direction, string $currentKey, string $currentDirection): string {
        if ($currentKey === $key) return $currentDirection === 'asc' ? 'desc' : 'asc';
        return self::defaultDirection($key);
    }

    /**
     * Stable sort over the whole result set. Empty values stay last in both directions,
     * and the row identity breaks ties so equal values never reorder between requests.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function sort(array $rows, string $key, string $direction, string $table): array {
        $fields = self::fields($table);
        if (!isset($fields[$key])) return $rows;
        $field = $fields[$key];
        $numeric = in_array($key, array('term_number', 'class', 'replacement', 'urgency'), true);
        $idField = $table === 'enrolment' ? 'enrolment_id' : 'request_id';
        usort($rows, static function (array $a, array $b) use ($field, $direction, $numeric, $idField): int {
            $comparison = self::compare($a[$field] ?? '', $b[$field] ?? '', $direction, $numeric);
            if ($comparison !== 0) return $comparison;
            return (int) ($a[$idField] ?? 0) <=> (int) ($b[$idField] ?? 0);
        });
        return $rows;
    }

    /** @return array<string,string> */
    private static function fields(string $table): array {
        if ($table === 'enrolment') {
            return array(
                'student' => 'student_name',
                'instrument' => 'instrument_name',
                'teacher' => 'teacher_name',
                'next_class' => 'next_class_utc',
                'term' => 'term_reference',
                'term_number' => 'term_sequence',
                'class' => 'class_completed',
                'replacement' => 'replacement_used',
            );
        }
        if ($table === 'coordination') {
            return array(
                'student' => 'student_name',
                'intake' => 'request_created_at',
                'teacher' => 'teacher_name',
                'requested' => 'first_requested_utc',
                'urgency' => 'urgency_rank',
            );
        }
        return array(
            'student' => 'student_name',
            'intake' => 'request_created_at',
            'course' => 'course_name',
            'instrument' => 'instrument_name',
            'teacher' => 'teacher_name',
            'booked' => 'starts_at_utc',
            'lapsed' => 'ends_at_utc',
            'term' => 'term_reference',
            'expiry' => 'expiry_at',
        );
    }

    private static function compare(mixed $a, mixed $b, string $direction, bool $numeric): int {
        if ($numeric) {
            $comparison = ((float) $a) <=> ((float) $b);
        } else {
            $a = trim((string) $a);
            $b = trim((string) $b);
            if ($a === '' && $b === '') return 0;
            if ($a === '') return 1;
            if ($b === '') return -1;
            $comparison = strcasecmp($a, $b);
        }
        return $direction === 'desc' ? -$comparison : $comparison;
    }
}
