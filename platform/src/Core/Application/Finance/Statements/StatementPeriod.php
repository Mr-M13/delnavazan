<?php
namespace Delnavazan\Platform\Core\Application\Finance\Statements;

use Delnavazan\Platform\Core\Application\Finance\{FinancePolicyService,FinanceRule};
use Delnavazan\Platform\Core\Support\PersianCalendar;

/**
 * The single statement-period authority (§10.1).
 *
 * A period is constructed once — from the operator's inclusive local calendar dates or from a
 * calendar month — and the statement timezone policy is resolved at that construction. The resolved
 * binding (the IANA zone and the exact policy version) travels with the period through preview,
 * draft, issuance and read, and no downstream seam re-resolves it. Recording a later policy version
 * therefore can never change what a period that already exists means, and the individual and batch
 * entry points can never read one operator date as two different instants.
 *
 * A period whose policy is still unset stays honest about it: the binding is absent, the draft
 * records the unset timezone triple and the issuance gate refuses it. The boundaries are still
 * interpreted in the documented academy fallback, so the period an operator previewed is the period
 * they draft.
 */
final class StatementPeriod {
    /** The academy fallback, used only while the statement timezone policy is unset. */
    public const FALLBACK_TIMEZONE = PersianCalendar::DEFAULT_TIMEZONE;

    /**
     * Resolve the statement timezone policy once, at period construction.
     *
     * @return array{timezone:?string,timezone_policy_version:?int}
     */
    public static function resolve(?FinancePolicyService $policies, string $atUtc, bool $checked = false): array {
        if ($policies === null || !FinanceRule::utc($atUtc)) return self::binding(null, null);
        $policy = $policies->resolve(FinanceRule::UNSET_POLICY_KEY, $atUtc, $checked);
        return !empty($policy['set'])
            ? self::binding((string) ($policy['value'] ?? ''), isset($policy['version']) ? (int) $policy['version'] : null)
            : self::binding(null, null);
    }

    /**
     * A validated zone/version pair: both recorded, or both absent. A half-recorded binding is never
     * constructed, because a period must never carry a zone whose policy version is unknown.
     *
     * @return array{timezone:?string,timezone_policy_version:?int}
     */
    public static function binding(?string $timezone, ?int $version): array {
        $timezone = $timezone === null ? '' : trim($timezone);
        if ($timezone === '') return array('timezone' => null, 'timezone_policy_version' => null);
        if (!FinanceRule::timezone($timezone) || $version === null || $version < 1) throw new \InvalidArgumentException('statement_period_timezone_invalid');
        return array('timezone' => $timezone, 'timezone_policy_version' => $version);
    }

    /**
     * The binding a constructed period — or a bare binding — already carries, or null when it carries
     * none yet. A period array names the recorded zone `statement_timezone` (its `timezone` is the
     * boundary/display zone); a bare binding names it `timezone` and always carries the version key.
     *
     * @param array<string,mixed>|null $carrier
     * @return array{timezone:?string,timezone_policy_version:?int}|null
     */
    public static function bindingOf(?array $carrier): ?array {
        if (!is_array($carrier)) return null;
        if (array_key_exists('statement_timezone', $carrier)) $key = 'statement_timezone';
        elseif (array_key_exists('timezone_policy_version', $carrier)) $key = 'timezone';
        else return null;
        return self::binding(
            ($carrier[$key] ?? null) === null ? null : (string) $carrier[$key],
            isset($carrier['timezone_policy_version']) ? (int) $carrier['timezone_policy_version'] : null
        );
    }

    /**
     * The zone that interprets a period's local dates: the zone the period carries, never a silent
     * substitution. Only a period that carries no zone at all (policy still unset) falls back.
     */
    public static function boundaryTimezone(?string $timezone): string {
        $timezone = $timezone === null ? '' : trim($timezone);
        return $timezone === '' ? self::FALLBACK_TIMEZONE : $timezone;
    }

    /**
     * Operator-entered inclusive local dates to one half-open UTC range in the period's zone.
     *
     * Both statement entry points call this, so one local date always means one instant. The end is
     * the local midnight after the inclusive end date. A daylight-saving transition is resolved by
     * the zone database, so the conversion is deterministic for a given tzdata version.
     *
     * @param array{timezone:?string,timezone_policy_version:?int} $binding
     * @return array{start_utc:string,end_utc:string,start_local:string,end_local:string,timezone:string,statement_timezone:?string,timezone_policy_version:?int}
     */
    public static function fromLocalDates(string $startDate, string $endDate, array $binding): array {
        $binding = self::bindingOf($binding);
        if ($binding === null) throw new \InvalidArgumentException('statement_period_timezone_invalid');
        $zone = self::zone(self::boundaryTimezone($binding['timezone']));
        $startLocal = self::localMidnight($startDate, $zone);
        $endLocal = self::localMidnight($endDate, $zone)->modify('+1 day');
        $startUtc = $startLocal->setTimezone(new \DateTimeZone('UTC'));
        $endUtc = $endLocal->setTimezone(new \DateTimeZone('UTC'));
        if ($endUtc <= $startUtc) throw new \InvalidArgumentException('statement_period_invalid');
        return array(
            'start_utc' => $startUtc->format('Y-m-d H:i:s'),
            'end_utc' => $endUtc->format('Y-m-d H:i:s'),
            'start_local' => $startLocal->format('Y-m-d H:i:s'),
            'end_local' => $endLocal->format('Y-m-d H:i:s'),
            'timezone' => $zone->getName(),
            'statement_timezone' => $binding['timezone'],
            'timezone_policy_version' => $binding['timezone_policy_version'],
        );
    }

    /** §10.1: the human period label, rendered in the zone the period carries. */
    public static function label(string $startUtc, string $endUtc, string $timezone): string {
        $zone = self::zone($timezone);
        $start = (new \DateTimeImmutable($startUtc, new \DateTimeZone('UTC')))->setTimezone($zone);
        $end = (new \DateTimeImmutable($endUtc, new \DateTimeZone('UTC')))->setTimezone($zone);
        return $start->format('Y-m-d H:i') . '–' . $end->format('Y-m-d H:i') . ' ' . $zone->getName();
    }

    private static function zone(string $timezone): \DateTimeZone {
        try { return new \DateTimeZone($timezone); } catch (\Throwable) { throw new \InvalidArgumentException('statement_period_timezone_invalid'); }
    }

    private static function localMidnight(string $date, \DateTimeZone $zone): \DateTimeImmutable {
        $date = trim($date);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) throw new \InvalidArgumentException('statement_period_invalid');
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new \InvalidArgumentException('statement_period_invalid');
        return new \DateTimeImmutable($date . ' 00:00:00', $zone);
    }
}
