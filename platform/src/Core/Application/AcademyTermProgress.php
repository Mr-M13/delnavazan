<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * The one Academy term-progress composition.
 *
 * Every session indicator and the enrolment row's completed count are derived here from the
 * same canonical/legacy lesson rows. The formula is deliberately not a fifth calculation:
 *
 *  - the lesson's own lifecycle state is authoritative when it exists, and the legacy `status`
 *    is the fallback, because a `legacy_phase1` lesson has no `lifecycle_state`. This is the
 *    existing `COALESCE(lifecycle_state, status)` rule the Student profile already uses, not a
 *    fifth calculation;
 *  - the effective canonical delivery outcome decides absent/delivered evidence, never the clock;
 *  - funding comes from the Term's existing commercial funding plan, never from a new rule;
 *  - a session above the funded allowance is shown as not funded, but a factual outcome
 *    (completed, absent, cancelled) is never hidden by the funding state.
 *
 * The class is pure: the read service normalises the SQL rows and passes them in, so the whole
 * status table can be proved without a database.
 */
final class AcademyTermProgress {
    public const SESSIONS = 12;

    /** Display order also reads as a severity order in the accessible legend. */
    public const STATUS_LABELS = array(
        'completed' => 'Completed',
        'in_progress' => 'In progress',
        'awaiting' => 'Awaiting outcome',
        'cancelled' => 'Cancelled',
        'absent' => 'Absent',
        'rescheduled' => 'Rescheduled',
        'not_funded' => 'Not funded',
        'scheduled' => 'Scheduled',
        'not_scheduled' => 'Not scheduled',
    );

    /**
     * An enrolment without a Term has no session composition to show. It is not twelve
     * not-scheduled sessions: the visual must not invent a Term the enrolment does not have.
     *
     * @return array{slots:list<array<string,mixed>>,counts:array<string,int>,completed_lessons:int,funded_sessions:int,allocation:int,integrity:array{excess_standard:int,duplicate_sequence:int,replacement_lessons:int}}
     */
    public static function empty(): array {
        return array(
            'slots' => array(),
            'counts' => array_fill_keys(array_keys(self::STATUS_LABELS), 0),
            'completed_lessons' => 0,
            'funded_sessions' => 0,
            'allocation' => 0,
            'integrity' => array('excess_standard' => 0, 'duplicate_sequence' => 0, 'replacement_lessons' => 0),
        );
    }

    /**
     * Compose the 12 session indicators for one current Term.
     *
     * `fundingKnown=false` means the funding authority could not be read: funding coverage is
     * unknown (`funded_sessions` and each slot's `funded` are null) and no session may be labelled
     * funded or not funded from a failed read. A readable "no funding plan" remains `null` with
     * `fundingKnown=true` and preserves the full academic allocation.
     *
     * @param array{id?:int,lesson_allocation?:int,replacement_allowance?:int} $term
     * @param list<array<string,mixed>> $lessons Standard and replacement lesson rows for the Term.
     * @return array{slots:list<array<string,mixed>>,counts:array<string,int>,completed_lessons:int,funded_sessions:?int,allocation:int,integrity:array{excess_standard:int,duplicate_sequence:int,replacement_lessons:int}}
     */
    public static function compose(array $term, array $lessons, ?int $fundedAllowance, string $now, bool $fundingKnown = true): array {
        $allocation = (int) ($term['lesson_allocation'] ?? 0);
        if ($allocation < 1) $allocation = self::SESSIONS;
        $funded = $fundingKnown
            ? ($fundedAllowance === null ? $allocation : max(0, min($allocation, $fundedAllowance)))
            : null;

        $standard = array();
        $replacement = 0;
        $duplicates = 0;
        $excess = 0;
        foreach ($lessons as $lesson) {
            $type = (string) ($lesson['lesson_type'] ?? 'standard');
            if ($type === 'replacement') {
                $state = (string) ($lesson['state'] ?? '');
                if ($state === '') $state = (string) ($lesson['status'] ?? '');
                if ($state !== 'cancelled') $replacement++;
                continue;
            }
            // An academy-owed replacement is outside the Student allowance and the 12 term slots.
            if ($type === 'owed_replacement') continue;
            if ($type !== 'standard') continue;
            $sequence = (int) ($lesson['sequence'] ?? 0);
            if ($sequence < 1) {
                // A standard lesson without a sequence cannot own a session slot; it is an
                // integrity warning, never silently rendered as session 1.
                $excess++;
                continue;
            }
            if ($sequence > $allocation) {
                $excess++;
                continue;
            }
            if (isset($standard[$sequence])) {
                $duplicates++;
                // Keep the earliest row (the query orders by sequence then id); a second lesson
                // for the same sequence is an integrity warning, not a second indicator.
                continue;
            }
            $standard[$sequence] = $lesson;
        }

        $slots = array();
        $counts = array_fill_keys(array_keys(self::STATUS_LABELS), 0);
        $completedLessons = 0;
        for ($index = 1; $index <= $allocation; $index++) {
            $lesson = $standard[$index] ?? null;
            $isFunded = $funded === null ? null : ($index <= $funded);
            $slot = self::slot($index, $lesson, $isFunded, $now);
            $counts[$slot['status']]++;
            // The row's completed count uses the same lesson state the indicator read: the
            // lesson lifecycle/legacy status, never a predicted delivery.
            if ($lesson !== null) {
                $state = (string) ($lesson['state'] ?? '');
                if ($state === '') $state = (string) ($lesson['status'] ?? '');
                if ($state === 'completed') $completedLessons++;
            }
            $slots[] = $slot;
        }

        return array(
            'slots' => $slots,
            'counts' => $counts,
            'completed_lessons' => $completedLessons,
            'funded_sessions' => $funded,
            'allocation' => $allocation,
            'integrity' => array(
                'excess_standard' => $excess,
                'duplicate_sequence' => $duplicates,
                'replacement_lessons' => $replacement,
            ),
        );
    }

    /**
     * The renewal caption uses only stored Term history: the sequence that exists and the end
     * date of the previous Term. It is a description, never a renewal state change.
     *
     * @param list<array{sequence_number?:int,status?:string,ends_at?:string}> $history
     * @return array{renewal_count:int,caption:string,history:list<array<string,string>>}
     */
    public static function renewalCaption(int $termSequence, array $history): array {
        $rows = array();
        foreach ($history as $term) {
            $sequence = (int) ($term['sequence_number'] ?? 0);
            if ($sequence < 1) continue;
            $rows[$sequence] = array(
                'sequence' => (string) $sequence,
                'status' => (string) ($term['status'] ?? ''),
                'ends_at' => (string) ($term['ends_at'] ?? ''),
            );
        }
        ksort($rows);
        $renewalCount = 0;
        foreach (array_keys($rows) as $sequence) if ($sequence > 1) $renewalCount++;
        $previousEnd = '';
        foreach ($rows as $sequence => $row) {
            if ($sequence < max(1, $termSequence) && $row['ends_at'] !== '') $previousEnd = $row['ends_at'];
        }
        $caption = 'Renewed ' . $renewalCount . ' ' . ($renewalCount === 1 ? 'time' : 'times');
        if ($previousEnd !== '') {
            try {
                $caption .= ' · previous Term ended ' . (new \DateTimeImmutable($previousEnd, new \DateTimeZone('UTC')))
                    ->format('j M Y');
            } catch (\Throwable) {
                // A stored instant that cannot be formatted stays out of the caption.
            }
        }
        return array('renewal_count' => $renewalCount, 'caption' => $caption, 'history' => array_values($rows));
    }

    /**
     * @param array<string,mixed>|null $lesson
     * @return array<string,mixed>
     */
    private static function slot(int $index, ?array $lesson, ?bool $funded, string $now): array {
        $base = array(
            'index' => $index,
            'lesson_id' => 0,
            'status' => 'not_scheduled',
            'label' => self::STATUS_LABELS['not_scheduled'],
            'detail' => 'No class scheduled for this session.',
            'aria' => 'Session ' . $index . ': Not scheduled.',
            'starts_at_utc' => '',
            'ends_at_utc' => '',
            'local_date' => '',
            'local_time' => '',
            'timezone' => '',
            'rescheduled' => false,
            'funded' => $funded,
            'attendance_verified' => false,
        );
        if ($lesson === null) {
            if ($funded === false) {
                $base['status'] = 'not_funded';
                $base['label'] = self::STATUS_LABELS['not_funded'];
                $base['detail'] = 'This session is above the funded allowance for the Term.';
                $base['aria'] = 'Session ' . $index . ': Not funded.';
            }
            return $base;
        }

        $state = (string) ($lesson['state'] ?? '');
        if ($state === '') $state = (string) ($lesson['status'] ?? '');
        $outcome = (string) ($lesson['outcome_code'] ?? '');
        $delivered = $outcome === 'delivered';
        $starts = (string) ($lesson['starts_at_utc'] ?? '');
        $ends = (string) ($lesson['ends_at_utc'] ?? '');
        $rescheduled = (int) ($lesson['version_count'] ?? 0) > 1;

        $base['lesson_id'] = (int) ($lesson['lesson_id'] ?? 0);
        $base['starts_at_utc'] = $starts;
        $base['ends_at_utc'] = $ends;
        $base['local_date'] = (string) ($lesson['local_date'] ?? '');
        $base['local_time'] = (string) ($lesson['local_time'] ?? '');
        $base['timezone'] = (string) ($lesson['timezone'] ?? '');
        $base['rescheduled'] = $rescheduled;
        $base['attendance_verified'] = $delivered;

        if ($state === 'cancelled') {
            $status = 'cancelled';
            $detail = 'The class was cancelled; the cancellation evidence is preserved.';
        } elseif ($outcome === 'student_no_show') {
            $status = 'absent';
            $detail = 'The Student did not attend. This is a recorded outcome, not a clock inference.';
        } elseif ($state === 'completed') {
            $status = 'completed';
            $detail = $delivered
                ? 'Completed with verified delivered attendance.'
                : 'Completed, but no verified delivered attendance is recorded.';
        } elseif ($outcome !== '') {
            $status = 'awaiting';
            $detail = 'An outcome is recorded (' . $outcome . '); the class still awaits completion.';
        } elseif ($starts === '') {
            // A lesson row without any schedule is an integrity fact, not a scheduled class.
            $status = 'not_scheduled';
            $detail = 'This lesson has no schedule recorded.';
        } elseif ($funded === false) {
            $status = 'not_funded';
            $detail = 'This session is above the funded allowance for the Term.';
        } elseif ($starts !== '' && $starts <= $now && ($ends === '' || $ends > $now)) {
            $status = 'in_progress';
            $detail = 'The class has started and has not ended; attendance is not assumed.';
        } elseif ($rescheduled) {
            $status = 'rescheduled';
            $detail = 'This class was moved; the current occurrence is the authoritative time.';
        } elseif (($ends !== '' && $ends <= $now)) {
            $status = 'awaiting';
            $detail = 'The class has ended and no attendance outcome is recorded yet.';
        } else {
            $status = 'scheduled';
            $detail = 'Scheduled; attendance is not assumed.';
        }

        $when = '';
        if ($base['local_date'] !== '' && $base['local_time'] !== '') {
            $when = $base['local_date'] . ' ' . substr($base['local_time'], 0, 5);
            if ($base['timezone'] !== '') $when .= ' (' . $base['timezone'] . ')';
        }
        $base['status'] = $status;
        $base['label'] = self::STATUS_LABELS[$status];
        $base['detail'] = $detail . ($when !== '' ? ' ' . $when . '.' : '');
        $base['aria'] = 'Session ' . $index . ': ' . self::STATUS_LABELS[$status] . '. ' . $detail
            . ($when !== '' ? ' ' . $when . '.' : '');
        return $base;
    }
}
