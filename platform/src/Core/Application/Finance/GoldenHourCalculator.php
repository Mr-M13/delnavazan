<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * Pure golden-hour interval and bonus calculation.
 *
 * The lesson interval is canonical UTC. Each window is a wall-clock definition in the service
 * area's IANA timezone, so daylight-saving transitions shift the UTC window exactly as they shift
 * the coverage dashboard. Window resolution is delegated to GoldenHourWindowResolver: a window that
 * does not exist on a spring-forward day pays nothing, and the repeated fall-back hour is anchored
 * once. Boundaries are half-open (`[start, end)`); overlapping windows are merged
 * before money is calculated and the highest percentage wins each minute, so bonuses never stack.
 *
 * Every window is validated through GoldenHourWindowDefinition before a single minute is measured,
 * so a blank or malformed stored definition is refused with one controlled code that names the
 * policy version and the window instead of paying zero or letting a date parse error escape.
 */
final class GoldenHourCalculator {
    /**
     * @param list<array{weekdays:list<int>,start:string,end:string,bonus_basis_points:int}> $windows
     * @return array{total_seconds:int,eligible_seconds:int,eligible_minutes:int,seconds_by_basis_points:array<int,int>,highest_basis_points:int}
     */
    public static function eligibility(string $startsAtUtc, string $endsAtUtc, array $windows, string $timezone, string $policyLabel = ''): array {
        if (!GoldenHourRule::utc($startsAtUtc) || !GoldenHourRule::utc($endsAtUtc) || $endsAtUtc <= $startsAtUtc) {
            throw new \InvalidArgumentException('golden_hour_interval_invalid');
        }
        // The validated shape is the same one the pay service stores and the projection presents.
        $windows = GoldenHourWindowDefinition::normalizeList($windows, $policyLabel, $timezone);
        $utc = new \DateTimeZone('UTC');
        $lessonStart = (new \DateTimeImmutable($startsAtUtc, $utc))->getTimestamp();
        $lessonEnd = (new \DateTimeImmutable($endsAtUtc, $utc))->getTimestamp();
        $totalSeconds = max(1, $lessonEnd - $lessonStart);
        if ($windows === array()) {
            return array('total_seconds'=>$totalSeconds,'eligible_seconds'=>0,'eligible_minutes'=>0,'seconds_by_basis_points'=>array(),'highest_basis_points'=>0);
        }
        $intervals = array();
        // Each window carries its own service-area or global timezone. Iterating them separately is
        // required when an enrolment-area window and the global Iran window use different zones.
        foreach ($windows as $window) {
            $windowTimezone = (string) ($window['timezone'] ?? $timezone);
            if ($windowTimezone === '' || !in_array($windowTimezone, timezone_identifiers_list(), true)) {
                throw new \InvalidArgumentException('golden_hour_timezone_invalid');
            }
            $basisPoints = (int) ($window['bonus_basis_points'] ?? 0);
            if ($basisPoints <= 0) continue;
            $zone = new \DateTimeZone($windowTimezone);
            // Iterate local calendar dates around the Lesson, not local midnights: some zones have
            // no midnight on a transition day. Noon is always a stable anchor.
            $firstLocalDate = (new \DateTimeImmutable('@'.$lessonStart))->setTimezone($zone)->format('Y-m-d');
            $lastLocalDate = (new \DateTimeImmutable('@'.$lessonEnd))->setTimezone($zone)->format('Y-m-d');
            $firstDate = (new \DateTimeImmutable($firstLocalDate.' 12:00:00', $utc))->modify('-1 day');
            $lastDate = (new \DateTimeImmutable($lastLocalDate.' 12:00:00', $utc))->modify('+1 day');
            for ($date = $firstDate; $date <= $lastDate; $date = $date->modify('+1 day')) {
                $weekday = (int) $date->format('N');
                $weekdays = array_map('intval', (array) ($window['weekdays'] ?? array()));
                if (!in_array($weekday, $weekdays, true)) continue;
                // One authority resolves the wall-clock rule, including a spring-forward gap
                // (which cannot pay) and the repeated fall-back hour (anchored once).
                $resolved = GoldenHourWindowResolver::forLocalDate($date->format('Y-m-d'), (string) $window['start'], (string) $window['end'], $zone);
                foreach ($resolved as $interval) {
                    $startTs = max($lessonStart, $interval['start']);
                    $endTs = min($lessonEnd, $interval['end']);
                    if ($endTs <= $startTs) continue; // Half-open [start, end): exact end is not eligible.
                    $intervals[] = array($startTs, $endTs, $basisPoints);
                }
            }
        }
        if ($intervals === array()) {
            return array('total_seconds'=>$totalSeconds,'eligible_seconds'=>0,'eligible_minutes'=>0,'seconds_by_basis_points'=>array(),'highest_basis_points'=>0);
        }
        $boundaries = array();
        foreach ($intervals as $interval) { $boundaries[$interval[0]] = true; $boundaries[$interval[1]] = true; }
        $boundaries = array_keys($boundaries);
        sort($boundaries, SORT_NUMERIC);
        $secondsByBasisPoints = array();
        for ($index = 0; $index < count($boundaries) - 1; $index++) {
            $segmentStart = (int) $boundaries[$index];
            $segmentEnd = (int) $boundaries[$index + 1];
            if ($segmentEnd <= $segmentStart) continue;
            $highest = 0;
            foreach ($intervals as $interval) {
                if ($interval[0] <= $segmentStart && $interval[1] >= $segmentEnd) $highest = max($highest, $interval[2]);
            }
            if ($highest <= 0) continue;
            $secondsByBasisPoints[$highest] = ($secondsByBasisPoints[$highest] ?? 0) + ($segmentEnd - $segmentStart);
        }
        ksort($secondsByBasisPoints, SORT_NUMERIC);
        $eligibleSeconds = array_sum($secondsByBasisPoints);
        return array(
            'total_seconds' => $totalSeconds,
            'eligible_seconds' => $eligibleSeconds,
            'eligible_minutes' => (int) round($eligibleSeconds / 60),
            'seconds_by_basis_points' => $secondsByBasisPoints,
            'highest_basis_points' => $secondsByBasisPoints === array() ? 0 : (int) max(array_keys($secondsByBasisPoints)),
        );
    }

    /**
     * For a fixed per-session amount, the equivalent hourly rule is expressed proportionally:
     * bonus = session base x eligible payable seconds / total payable seconds x percentage.
     *
     * @param list<array{weekdays:list<int>,start:string,end:string,bonus_basis_points:int}> $windows
     * @return array{total_seconds:int,eligible_seconds:int,eligible_minutes:int,seconds_by_basis_points:array<int,int>,highest_basis_points:int,bonus_minor:int,total_minor:int,breakdown:list<array{basis_points:int,seconds:int,minutes:int,bonus_minor:int}>}
     */
    public static function calculate(int $baseAmountMinor, string $startsAtUtc, string $endsAtUtc, array $windows, string $timezone, string $policyLabel = ''): array {
        if ($baseAmountMinor < 0) throw new \InvalidArgumentException('golden_hour_amount_invalid');
        $eligibility = self::eligibility($startsAtUtc, $endsAtUtc, $windows, $timezone, $policyLabel);
        $denominator = $eligibility['total_seconds'] * GoldenHourRule::BASIS_POINTS_SCALE;
        $bonus = 0;
        $breakdown = array();
        foreach ($eligibility['seconds_by_basis_points'] as $basisPoints => $seconds) {
            $groupBonus = GoldenHourRule::mulDivRound($baseAmountMinor, ((int) $seconds) * ((int) $basisPoints), $denominator);
            $bonus += $groupBonus;
            $breakdown[] = array(
                'basis_points' => (int) $basisPoints,
                'seconds' => (int) $seconds,
                'minutes' => (int) round(((int) $seconds) / 60),
                'bonus_minor' => $groupBonus,
            );
        }
        return $eligibility + array('bonus_minor'=>$bonus,'total_minor'=>$baseAmountMinor + $bonus,'breakdown'=>$breakdown);
    }
}
