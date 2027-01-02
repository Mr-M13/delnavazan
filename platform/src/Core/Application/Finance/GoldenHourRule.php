<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Application\AcademyDemandWindowRule;
use Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney;

/**
 * Locked vocabulary and validation for golden-hour teacher pay.
 *
 * The existing AcademyDemandWindowRule remains the structural source of the serviced areas. This
 * class adds the pay rule around those same windows. A policy stores an exact integer percentage in
 * basis points (10,000 = 100%), never a floating-point amount, and every window is interpreted in
 * the policy's recorded timezone — never the Teacher's or the browser's timezone, and never a zone
 * supplied by a request body.
 */
final class GoldenHourRule {
    public const RULE_VERSION = 'golden_hour_pay_v2';
    public const BASIS_POINTS_SCALE = 10000;
    public const MAX_BONUS_BASIS_POINTS = 10000;
    public const POLICY_KEY_PREFIX = 'GOLDEN_HOUR_POLICY_';
    public const GLOBAL_IRAN_KEY = 'GLOBAL_IRAN';
    public const GLOBAL_IRAN_TIMEZONE = 'Asia/Tehran';
    public const DEFAULT_EFFECTIVE_FROM = '1970-01-01 00:00:00';

    /** The one canonical Enrolment service-area vocabulary. */
    public const SERVICE_AREA_KEYS = array('AU','EU','GB','NA_EAST','NA_WEST');
    public const REVIEW_SERVICE_AREA_REQUIRED = 'service_area_required';
    public const REVIEW_TEXT = 'Golden-hour bonus requires service-area review.';
    public const OUTCOME_APPLIED = 'bonus_applied';
    public const OUTCOME_NO_OVERLAP = 'no_eligible_overlap';
    public const OUTCOME_DISABLED = 'policy_disabled';
    public const OUTCOME_ZERO = 'policy_zero_percent';
    public const OUTCOME_AREA_REQUIRED = 'service_area_required';
    public const OUTCOME_LEGACY = 'legacy_migrated';
    /** ORP-FIN-016: an effective Student+Teacher agreement suppresses the golden-hour bonus. */
    public const OUTCOME_AGREEMENT_SUPPRESSED = 'agreement_suppressed';

    /** The global Iran-time window is an additional policy, not an Enrolment service area. */
    public static function globalDefinition(): array {
        return array(
            'area' => self::GLOBAL_IRAN_KEY,
            'label' => 'Iran global golden hours',
            'enabled' => false,
            'timezone' => self::GLOBAL_IRAN_TIMEZONE,
            'weekdays' => array(1,2,3,4,5,6,7),
            'start' => '16:00',
            'end' => '21:00',
            'periods' => array(array('start'=>'16:00','end'=>'21:00')),
            'bonus_basis_points' => 0,
            // A fresh/cleared policy deliberately has no payable windows. Older saved policies
            // without this marker still use their legacy period fields when decoded.
            'rules_configured' => true,
            'effective_from' => self::DEFAULT_EFFECTIVE_FROM,
            'effective_until' => null,
            'configured' => false,
            'setting_id' => null,
            'setting_version' => 0,
            'global' => true,
        );
    }

    /** @return array<string,array<string,mixed>> */
    public static function defaults(): array {
        $out = array();
        foreach (AcademyDemandWindowRule::regions() as $area => $region) {
            $out[$area] = array(
                'area' => (string) $area,
                'label' => (string) $region['label'],
                'enabled' => false,
                'timezone' => (string) $region['timezone'],
                'weekdays' => array(1,2,3,4,5,6,7),
                'start' => (string) $region['start'],
                'end' => (string) $region['end'],
                'periods' => array(array('start'=>(string) $region['start'],'end'=>(string) $region['end'])),
                'bonus_basis_points' => 0,
                'effective_from' => self::DEFAULT_EFFECTIVE_FROM,
                'effective_until' => null,
                'configured' => false,
                'setting_id' => null,
                'setting_version' => 0,
            );
        }
        return $out;
    }

    /** @return array<string,array<string,mixed>> */
    public static function areas(): array {
        return self::defaults();
    }

    /** Validate the explicit canonical Enrolment service-area key. A blank value is allowed but unresolved. */
    public static function serviceAreaKey(mixed $value): ?string {
        $key = strtoupper(trim((string) $value));
        if ($key === '') return null;
        if (!in_array($key, self::SERVICE_AREA_KEYS, true)) throw new \InvalidArgumentException('service_area_key_invalid');
        return $key;
    }

    /** @return array{area:?string,review_reason:?string} */
    public static function serviceAreaResolution(?string $serviceAreaKey): array {
        $key = self::serviceAreaKey($serviceAreaKey);
        if ($key === null) return array('area'=>null,'review_reason'=>self::REVIEW_SERVICE_AREA_REQUIRED);
        return array('area'=>$key,'review_reason'=>null);
    }

    /** Parse a finite, non-negative decimal percentage into exact basis points. */
    public static function percentageToBasisPoints(mixed $value): int {
        $raw = trim((string) $value);
        if ($raw === '' || preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/D', $raw, $matches) !== 1) {
            throw new \InvalidArgumentException('golden_hour_percentage_invalid');
        }
        $whole = (int) $matches[1];
        $fraction = isset($matches[2]) ? str_pad($matches[2], 2, '0') : '00';
        $basisPoints = $whole * 100 + (int) $fraction;
        if ($basisPoints < 0 || $basisPoints > self::MAX_BONUS_BASIS_POINTS) {
            throw new \InvalidArgumentException('golden_hour_percentage_invalid');
        }
        return $basisPoints;
    }

    /** Validate and canonicalise the one policy timezone. It is never read from a request body. */
    public static function normalizeTimezone(mixed $value): string {
        $timezone = trim((string) $value);
        if ($timezone === '' || strlen($timezone) > 64) throw new \InvalidArgumentException('golden_hour_timezone_invalid');
        $identifiers = timezone_identifiers_list();
        if (in_array($timezone, $identifiers, true)) return $timezone;
        foreach ($identifiers as $identifier) {
            if (strcasecmp($identifier, $timezone) === 0) return $identifier;
        }
        throw new \InvalidArgumentException('golden_hour_timezone_invalid');
    }

    /** A normalised, validated policy value, still unpersisted. */
    public static function normalizePolicy(string $area, array $input, array $defaults): array {
        $definitions = self::defaults();
        $definitions[self::GLOBAL_IRAN_KEY] = self::globalDefinition();
        if (!isset($definitions[$area])) throw new \InvalidArgumentException('golden_hour_area_invalid');
        // The stored policy zone is server-side state, never a request field: the policy service
        // supplies a recorded version's zone as `stored_timezone`, and a new policy uses its area
        // definition. A `timezone` key in the input is deliberately ignored.
        $timezone = self::normalizeTimezone($input['stored_timezone'] ?? $defaults['timezone']);
        // `rules` is authoritative only when it was deliberately submitted by the
        // current editor. Older policy versions stored an empty `rules` array while
        // still relying on their legacy weekday/period fields, so the marker keeps
        // those records readable without making an intentional empty policy grow a
        // default 16:00–21:00 window again.
        $rulesConfigured = array_key_exists('rules', $input) && is_array($input['rules']);
        $rules = self::normalizeRules($input['rules'] ?? null, $defaults);
        if ($rulesConfigured && $rules === array()) {
            $effectiveFrom = trim((string) ($input['effective_from'] ?? $defaults['effective_from']));
            if (!self::utc($effectiveFrom)) throw new \InvalidArgumentException('golden_hour_effective_from_invalid');
            $effectiveUntilRaw = trim((string) ($input['effective_until'] ?? ''));
            $effectiveUntil = null;
            if ($effectiveUntilRaw !== '') {
                if (!self::utc($effectiveUntilRaw) || $effectiveUntilRaw <= $effectiveFrom) throw new \InvalidArgumentException('golden_hour_effective_until_invalid');
                $effectiveUntil = $effectiveUntilRaw;
            }
            return array(
                'area' => $area,
                'label' => (string) ($defaults['label'] ?? $area),
                // An empty rule set is an explicit disabled policy, never an
                // accidentally enabled policy with invisible default windows.
                'enabled' => false,
                'timezone' => $timezone,
                'weekdays' => array(),
                'start' => '',
                'end' => '',
                'periods' => array(),
                'bonus_basis_points' => 0,
                'rules' => array(),
                'rules_configured' => true,
                'effective_from' => $effectiveFrom,
                'effective_until' => $effectiveUntil,
                'configured' => true,
                'setting_id' => null,
                'setting_version' => 0,
            );
        }
        $weekdays = $rules !== array() ? (array) $rules[0]['weekdays'] : ($input['weekdays'] ?? $defaults['weekdays']);
        if (is_string($weekdays)) $weekdays = preg_split('/[^0-9]+/', $weekdays, -1, PREG_SPLIT_NO_EMPTY) ?: array();
        if (!is_array($weekdays)) throw new \InvalidArgumentException('golden_hour_weekdays_invalid');
        $weekdays = array_values(array_unique(array_map('intval', $weekdays)));
        sort($weekdays, SORT_NUMERIC);
        if ($weekdays === array()) throw new \InvalidArgumentException('golden_hour_weekdays_invalid');
        foreach ($weekdays as $weekday) if ($weekday < 1 || $weekday > 7) throw new \InvalidArgumentException('golden_hour_weekdays_invalid');
        $periodsInput = $rules !== array() ? array(array('start' => $rules[0]['start'], 'end' => $rules[0]['end'])) : ($input['periods'] ?? null);
        if (!is_array($periodsInput) || $periodsInput === array()) {
            $periodsInput = array(array(
                'start' => (string) ($input['start'] ?? ($defaults['periods'][0]['start'] ?? $defaults['start'])),
                'end' => (string) ($input['end'] ?? ($defaults['periods'][0]['end'] ?? $defaults['end'])),
            ));
        }
        if (count($periodsInput) > 12) throw new \InvalidArgumentException('golden_hour_periods_too_many');
        $periods = array();
        foreach ($periodsInput as $period) {
            if (!is_array($period)) throw new \InvalidArgumentException('golden_hour_window_invalid');
            $start = self::normalizeTime((string) ($period['start'] ?? ''));
            $end = self::normalizeTime((string) ($period['end'] ?? ''), true);
            if (self::minutes($start) >= 1440) throw new \InvalidArgumentException('golden_hour_window_invalid');
            if (self::minutes($end) === self::minutes($start)) throw new \InvalidArgumentException('golden_hour_window_invalid');
            $periods[] = array('start' => $start, 'end' => $end);
        }
        if ($periods === array()) throw new \InvalidArgumentException('golden_hour_window_invalid');
        $start = $periods[0]['start'];
        $end = $periods[0]['end'];
        $effectiveFrom = trim((string) ($input['effective_from'] ?? $defaults['effective_from']));
        if (!self::utc($effectiveFrom)) throw new \InvalidArgumentException('golden_hour_effective_from_invalid');
        $effectiveUntilRaw = trim((string) ($input['effective_until'] ?? ''));
        $effectiveUntil = null;
        if ($effectiveUntilRaw !== '') {
            if (!self::utc($effectiveUntilRaw) || $effectiveUntilRaw <= $effectiveFrom) throw new \InvalidArgumentException('golden_hour_effective_until_invalid');
            $effectiveUntil = $effectiveUntilRaw;
        }
        return array(
            'area' => $area,
            'label' => (string) ($defaults['label'] ?? $area),
            'enabled' => !empty($input['enabled']),
            'timezone' => $timezone,
            'weekdays' => $weekdays,
            'start' => $start,
            'end' => $end,
            'periods' => $periods,
            // A rule-based policy has no single rate: rows may pay different percentages. This
            // scalar is the highest configured row, kept only for the legacy readers and the audit
            // shape. Pay, enablement and previews resolve the real per-window rates with
            // effectiveBonus(); none of them treats this value as the policy's rate.
            'bonus_basis_points' => $rules !== array() ? self::highestRuleBasisPoints($rules) : self::percentageToBasisPoints($input['bonus_percentage'] ?? 0),
            'rules' => $rules,
            'rules_configured' => $rulesConfigured,
            'effective_from' => $effectiveFrom,
            'effective_until' => $effectiveUntil,
            'configured' => true,
            'setting_id' => null,
            'setting_version' => 0,
        );
    }

    /**
     * Normalise the editable weekday/time/bonus rows and reject overlapping intervals.
     *
     * Each row is one local time window for one or more weekdays. A row may cross local midnight
     * when its finish is earlier than its start. Overlap is checked across the week, including the
     * spill from an overnight row into the following day.
     *
     * @return list<array{weekdays:list<int>,start:string,end:string,bonus_basis_points:int,effective_from:string}>
     */
    private static function normalizeRules(mixed $input, array $defaults): array {
        if (!is_array($input) || $input === array()) return array();
        if (count($input) > 12) throw new \InvalidArgumentException('golden_hour_periods_too_many');
        $rules = array();
        foreach ($input as $row) {
            if (!is_array($row)) throw new \InvalidArgumentException('golden_hour_window_invalid');
            $weekdays = $row['weekdays'] ?? array();
            if (is_string($weekdays)) $weekdays = preg_split('/[^0-9]+/', $weekdays, -1, PREG_SPLIT_NO_EMPTY) ?: array();
            if (!is_array($weekdays)) throw new \InvalidArgumentException('golden_hour_weekdays_invalid');
            $weekdays = array_values(array_unique(array_map('intval', $weekdays)));
            sort($weekdays, SORT_NUMERIC);
            if ($weekdays === array()) throw new \InvalidArgumentException('golden_hour_weekdays_invalid');
            foreach ($weekdays as $weekday) if ($weekday < 1 || $weekday > 7) throw new \InvalidArgumentException('golden_hour_weekdays_invalid');
            $start = self::normalizeTime((string) ($row['start'] ?? ''));
            $end = self::normalizeTime((string) ($row['end'] ?? ''), true);
            if (self::minutes($start) >= 1440) throw new \InvalidArgumentException('golden_hour_window_invalid');
            if (self::minutes($end) === self::minutes($start)) throw new \InvalidArgumentException('golden_hour_window_invalid');
            $effectiveFrom = trim((string) ($row['effective_from'] ?? ''));
            if ($effectiveFrom === '') $effectiveFrom = (string) ($defaults['effective_from'] ?? self::DEFAULT_EFFECTIVE_FROM);
            if (!self::utc($effectiveFrom)) throw new \InvalidArgumentException('golden_hour_effective_from_invalid');
            $bonusInput = $row['bonus_percentage'] ?? (isset($row['bonus_basis_points']) ? number_format(((int)$row['bonus_basis_points']) / 100, 2, '.', '') : 0);
            $rules[] = array(
                'weekdays' => $weekdays,
                'start' => $start,
                'end' => $end,
                'bonus_basis_points' => self::percentageToBasisPoints($bonusInput),
                'effective_from' => $effectiveFrom,
            );
        }
        self::assertNoOverlaps($rules);
        return $rules;
    }

    /** The highest configured row rate; a display summary only, never per-window pay authority. @param list<array<string,mixed>> $rules */
    private static function highestRuleBasisPoints(array $rules): int {
        $highest = 0;
        foreach ($rules as $rule) $highest = max($highest, (int) ($rule['bonus_basis_points'] ?? 0));
        return $highest;
    }

    /** @param list<array{weekdays:list<int>,start:string,end:string,effective_from:string}> $rules */
    private static function assertNoOverlaps(array $rules): void {
        $intervals = array();
        foreach ($rules as $index => $rule) {
            $start = self::minutes((string)$rule['start']);
            $end = self::minutes((string)$rule['end']);
            if ($end <= $start) $end += 1440;
            foreach ((array)$rule['weekdays'] as $weekday) {
                $base = ((int)$weekday - 1) * 1440;
                foreach (array(-10080, 0, 10080) as $shift) {
                    $intervals[] = array($index, $base + $start + $shift, $base + $end + $shift);
                }
            }
        }
        foreach ($intervals as $left) {
            foreach ($intervals as $right) {
                if ($left[0] === $right[0]) continue;
                if (!($left[1] < $right[2] && $right[1] < $left[2])) continue;
                // A later row for the identical window succeeds the earlier row at its own effective
                // instant, so the two never co-exist; that is succession, not an overlap. Two rows for
                // the same window at the same instant are still refused as ambiguous.
                if (self::sameWindow($rules[$left[0]], $rules[$right[0]]) && (string) $rules[$left[0]]['effective_from'] !== (string) $rules[$right[0]]['effective_from']) continue;
                throw new \InvalidArgumentException('golden_hour_period_overlap');
            }
        }
    }

    /** Whether two rows describe the identical local window: same weekdays, start and finish. */
    private static function sameWindow(array $left, array $right): bool {
        if ((string) ($left['start'] ?? '') !== (string) ($right['start'] ?? '')) return false;
        if ((string) ($left['end'] ?? '') !== (string) ($right['end'] ?? '')) return false;
        $days = static function (array $rule): array {
            $value = array_values(array_unique(array_map('intval', (array) ($rule['weekdays'] ?? array()))));
            sort($value, SORT_NUMERIC);
            return $value;
        };
        return $days($left) === $days($right);
    }

    /**
     * The rows in force at an occurrence instant.
     *
     * A row is in force from its own effective_from until an identical-window successor begins. The
     * successor closes its predecessor instead of stacking with it, so a later policy may lower a
     * percentage without the earlier, larger percentage winning the calculator's per-minute maximum.
     *
     * @param list<array<string,mixed>> $rules
     * @return list<array<string,mixed>>
     */
    public static function rulesAt(array $rules, string $atUtc): array {
        if (!self::utc($atUtc)) throw new \InvalidArgumentException('golden_hour_occurrence_instant_invalid');
        $started = array();
        foreach ($rules as $rule) {
            if (!is_array($rule)) continue;
            $from = (string) ($rule['effective_from'] ?? '');
            if ($from === '' || $from > $atUtc) continue;
            $started[] = $rule;
        }
        return self::collapseSuccessors($started);
    }

    /**
     * Drop every row that an identical-window row with a later effective instant succeeds.
     *
     * Presentation uses the same closure as pay resolution, so a superseded row is never displayed
     * beside the row that replaced it.
     *
     * @param list<array<string,mixed>> $rules
     * @return list<array<string,mixed>>
     */
    public static function collapseSuccessors(array $rules): array {
        $rows = array();
        foreach ($rules as $rule) if (is_array($rule)) $rows[] = $rule;
        $open = array();
        foreach ($rows as $rule) {
            $succeeded = false;
            foreach ($rows as $successor) {
                if ($successor === $rule || !self::sameWindow($rule, $successor)) continue;
                if ((string) ($successor['effective_from'] ?? '') <= (string) ($rule['effective_from'] ?? '')) continue;
                $succeeded = true;
                break;
            }
            if (!$succeeded) $open[] = $rule;
        }
        return $open;
    }

    /**
     * The bonus rows in force at an occurrence instant, using the same successor closure as pay.
     *
     * A rule-based policy is resolved by each row's own effective date. A legacy policy never used
     * the row editor, so its stored periods carry the one recorded percentage. This never reads a
     * policy-level scalar as the rate of a row that pays something else.
     *
     * @param array<string,mixed> $policy
     * @return list<array<string,mixed>>
     */
    public static function effectiveRules(array $policy, string $atUtc): array {
        if (!self::utc($atUtc)) throw new \InvalidArgumentException('golden_hour_occurrence_instant_invalid');
        $rules = is_array($policy['rules'] ?? null) ? array_values(array_filter($policy['rules'], static fn($rule): bool => is_array($rule))) : array();
        if ($rules !== array()) return self::rulesAt($rules, $atUtc);
        $periods = array();
        foreach ((array) ($policy['periods'] ?? array()) as $period) {
            if (!is_array($period)) continue;
            $periods[] = array(
                'weekdays' => array_values(array_map('intval', (array) ($policy['weekdays'] ?? array()))),
                'start' => (string) ($period['start'] ?? ''),
                'end' => (string) ($period['end'] ?? ''),
                'bonus_basis_points' => (int) ($policy['bonus_basis_points'] ?? 0),
                'effective_from' => (string) ($policy['effective_from'] ?? ''),
            );
        }
        return $periods;
    }

    /**
     * The effective per-window bonus at an occurrence instant.
     *
     * Rows may pay different percentages, so there is no honest single rate: the summary exposes
     * every positive rate in force and never blends them into an amount no window pays. Callers
     * present the one rate when it is alone and a labelled range when several apply.
     *
     * @param array<string,mixed> $policy
     * @return array{enabled:bool,rates:list<int>,min:?int,max:?int,mixed:bool,rules:list<array<string,mixed>>}
     */
    public static function effectiveBonus(array $policy, string $atUtc): array {
        $rows = self::effectiveRules($policy, $atUtc);
        $rates = array();
        foreach ($rows as $row) {
            $points = (int) ($row['bonus_basis_points'] ?? 0);
            if ($points > 0) $rates[$points] = true;
        }
        $rates = array_keys($rates);
        sort($rates, SORT_NUMERIC);
        return array(
            'enabled' => !empty($policy['enabled']) && $rates !== array(),
            'rates' => $rates,
            'min' => $rates !== array() ? (int) $rates[0] : null,
            'max' => $rates !== array() ? (int) $rates[count($rates) - 1] : null,
            'mixed' => count($rates) > 1,
            'timezone' => (string) ($policy['timezone'] ?? self::GLOBAL_IRAN_TIMEZONE),
            'rules' => $rows,
        );
    }

    /**
     * Close every version's half-open interval at the next version's effective instant.
     *
     * History is append-only, so a prior version is never rewritten to record its own end. The
     * closure is derived from the successor already present in the recorded history, which keeps a
     * historical occurrence resolving to the version that covered it.
     *
     * @param list<array<string,mixed>> $versions
     * @return list<array<string,mixed>>
     */
    public static function closeIntervals(array $versions): array {
        $ordered = array();
        foreach ($versions as $version) if (is_array($version)) $ordered[] = $version;
        if ($ordered === array()) return array();
        usort($ordered, static function (array $left, array $right): int {
            $cmp = strcmp((string) ($left['effective_from'] ?? ''), (string) ($right['effective_from'] ?? ''));
            if ($cmp !== 0) return $cmp;
            return (int) ($left['setting_version'] ?? 0) <=> (int) ($right['setting_version'] ?? 0);
        });
        foreach ($ordered as $index => $version) {
            $next = isset($ordered[$index + 1]) ? (string) ($ordered[$index + 1]['effective_from'] ?? '') : '';
            $until = $version['effective_until'] ?? null;
            $until = $until === null || $until === '' ? null : (string) $until;
            if ($next !== '' && ($until === null || $next < $until)) $until = $next;
            $ordered[$index]['effective_until'] = $until;
        }
        return $ordered;
    }

    /**
     * Resolve the version whose half-open effective interval covers an occurrence instant.
     * Versions are ordered by effective date and then by recorded setting version, and each version's
     * interval is closed by the successor that follows it.
     */
    public static function resolveVersion(array $versions, string $atUtc): ?array {
        if (!self::utc($atUtc)) throw new \InvalidArgumentException('golden_hour_occurrence_instant_invalid');
        $eligible = array();
        foreach (self::closeIntervals($versions) as $version) {
            $from = (string) ($version['effective_from'] ?? '');
            $until = $version['effective_until'] ?? null;
            if ($from === '' || $from > $atUtc) continue;
            if ($until !== null && (string) $until <= $atUtc) continue;
            $eligible[] = $version;
        }
        if ($eligible === array()) return null;
        usort($eligible, static function (array $left, array $right): int {
            $cmp = strcmp((string) $right['effective_from'], (string) $left['effective_from']);
            if ($cmp !== 0) return $cmp;
            return (int) ($right['setting_version'] ?? 0) <=> (int) ($left['setting_version'] ?? 0);
        });
        return $eligible[0];
    }

    /** The plain-language administrator preview, using the actual configured currency. */
    public static function previewText(int $baseMinor, string $currency, int $basisPoints, string $timezone): string {
        $bonus = self::percentageAmount($baseMinor, $basisPoints);
        $total = $baseMinor + $bonus;
        $base = PricingMoney::format($baseMinor, $currency);
        $totalText = PricingMoney::format($total, $currency);
        $bonusText = PricingMoney::format($bonus, $currency);
        return sprintf(
            'A base rate of %s/hour becomes %s/hour during an eligible window (%s%% · %s). A 60-minute lesson entirely inside a window earns a %s bonus.',
            $base,
            $totalText,
            self::percentageLabel($basisPoints),
            $timezone,
            $bonusText
        );
    }

    /**
     * Plain-language preview for every configured window rate.
     *
     * A mixed policy is shown as the real range of row rates, never as a blended average that no
     * window pays. A single rate reads exactly like previewText().
     *
     * @param list<int> $basisPoints
     */
    public static function previewRangeText(int $baseMinor, string $currency, array $basisPoints, string $timezone): string {
        $rates = array();
        foreach ($basisPoints as $points) {
            $points = (int) $points;
            if ($points > 0) $rates[$points] = true;
        }
        $rates = array_keys($rates);
        sort($rates, SORT_NUMERIC);
        if (count($rates) <= 1) return self::previewText($baseMinor, $currency, $rates === array() ? 0 : (int) $rates[0], $timezone);
        $low = self::percentageAmount($baseMinor, (int) $rates[0]);
        $high = self::percentageAmount($baseMinor, (int) $rates[count($rates) - 1]);
        return sprintf(
            'A base rate of %s/hour earns between %s and %s/hour during an eligible window, depending on the row (%s%%–%s%% · %s). A 60-minute lesson entirely inside a window earns between %s and %s bonus.',
            PricingMoney::format($baseMinor, $currency),
            PricingMoney::format($baseMinor + $low, $currency),
            PricingMoney::format($baseMinor + $high, $currency),
            self::percentageLabel((int) $rates[0]),
            self::percentageLabel((int) $rates[count($rates) - 1]),
            $timezone,
            PricingMoney::format($low, $currency),
            PricingMoney::format($high, $currency)
        );
    }

    /** A percentage as a short human label (12.5, 20, 0). */
    public static function percentageLabel(int $basisPoints): string {
        return rtrim(rtrim(number_format($basisPoints / 100, 2, '.', ''), '0'), '.');
    }

    /** Exact percentage of an exact minor-unit amount, rounded half-up once. */
    public static function percentageAmount(int $amountMinor, int $basisPoints): int {
        if ($amountMinor < 0) throw new \InvalidArgumentException('golden_hour_amount_invalid');
        if ($basisPoints < 0 || $basisPoints > self::MAX_BONUS_BASIS_POINTS) throw new \InvalidArgumentException('golden_hour_percentage_invalid');
        return self::mulDivRound($amountMinor, $basisPoints, self::BASIS_POINTS_SCALE);
    }

    /** Exact non-negative round-half-up multiplication without overflowing on large minor amounts. */
    public static function mulDivRound(int $amount, int $multiplier, int $divisor): int {
        if ($amount < 0 || $multiplier < 0 || $divisor < 1) throw new \InvalidArgumentException('golden_hour_amount_invalid');
        $quotient = intdiv($amount, $divisor);
        $remainder = $amount % $divisor;
        return $quotient * $multiplier + intdiv($remainder * $multiplier + intdiv($divisor, 2), $divisor);
    }

    public static function utc(string $value): bool {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value) !== 1) return false;
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        return $parsed !== false && $parsed->format('Y-m-d H:i:s') === $value;
    }

    public static function minutes(string $time): int {
        $parts = array_map('intval', explode(':', $time));
        return (($parts[0] ?? 0) * 60) + ($parts[1] ?? 0);
    }

    private static function normalizeTime(string $value, bool $allowDayEnd = false): string {
        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/D', trim($value), $matches) !== 1) {
            throw new \InvalidArgumentException('golden_hour_window_invalid');
        }
        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        if ($allowDayEnd && $hour === 24 && $minute === 0) return '24:00';
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) throw new \InvalidArgumentException('golden_hour_window_invalid');
        return sprintf('%02d:%02d', $hour, $minute);
    }
}
