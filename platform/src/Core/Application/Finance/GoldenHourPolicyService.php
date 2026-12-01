<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceSettingsRepository;

/**
 * Versioned golden-hour window and bonus policy.
 *
 * It deliberately reuses `finance_settings` for configuration and policy history only. Committed
 * per-Lesson details live in the dedicated immutable snapshot-detail table. Installing the feature
 * writes no policy row, so the default remains disabled at 0%; no migration backfills a historical
 * Lesson.
 */
final class GoldenHourPolicyService {
    private const CAPABILITY = 'dzn_manage_teacher_rates';

    public function __construct(private ?FinanceSettingsRepository $settings = null) {
        $this->settings ??= new FinanceSettingsRepository();
    }

    /** The structural defaults, shared with the coverage dashboard. @return array<string,array<string,mixed>> */
    public function defaults(): array {
        return GoldenHourRule::defaults();
    }

    /** Golden-hour pay now has one policy: the global Iran/Asia-Tehran window. */
    public function definitions(): array {
        return array(GoldenHourRule::GLOBAL_IRAN_KEY => GoldenHourRule::globalDefinition());
    }

    /** The latest recorded policy for display, or the disabled structural default. */
    public function latest(string $area): array {
        $defaults = $this->definitions();
        if (!isset($defaults[$area])) throw new \InvalidArgumentException('golden_hour_area_invalid');
        $history = $this->settings->history($this->key($area));
        if ($history === array()) return $defaults[$area];
        $row = $history[0];
        return $this->decode($row, $defaults[$area]);
    }

    /**
     * The recorded versions with their derived interval closure, newest first.
     *
     * History is append-only, so each version's `effective_until` is the successor's own
     * `effective_from` rather than a value written back into an older row.
     *
     * @return list<array<string,mixed>>
     */
    public function recordedHistory(string $area): array {
        $defaults = $this->definitions();
        if (!isset($defaults[$area])) throw new \InvalidArgumentException('golden_hour_area_invalid');
        $versions = array();
        foreach ($this->settings->history($this->key($area)) as $row) $versions[] = $this->decode($row, $defaults[$area]);
        return array_reverse(GoldenHourRule::closeIntervals($versions));
    }

    /**
     * Resolve the policy version that covers the Lesson occurrence instant.
     * The occurrence date, not the date an administrator opens a page, decides effectiveness.
     */
    public function resolveAt(string $area, string $occurrenceStartsAtUtc): array {
        $defaults = $this->definitions();
        if (!isset($defaults[$area])) throw new \InvalidArgumentException('golden_hour_area_invalid');
        $versions = array();
        foreach ($this->settings->history($this->key($area)) as $row) {
            $versions[] = $this->decode($row, $defaults[$area]);
        }
        $resolved = GoldenHourRule::resolveVersion($versions, $occurrenceStartsAtUtc);
        if ($resolved !== null) return $resolved;
        return $defaults[$area];
    }

    /**
     * Structural coverage windows. The coverage dashboard remains independent of Iran pay policy.
     *
     * @return array<string,array<string,mixed>>
     */
    public function coverageWindows(): array {
        return GoldenHourRule::defaults();
    }

    /**
     * Whether the global Iran policy has an effective enabled bonus at an occurrence instant.
     *
     * Enablement is read from the same per-window rows pay uses, so a 0% first row never hides a
     * later row that pays, and a 0% row never pays on its own.
     */
    public function anyEnabledAt(string $occurrenceStartsAtUtc): bool {
        return $this->effectiveBonusAt($occurrenceStartsAtUtc)['enabled'];
    }

    /**
     * The effective per-window bonus in force at an occurrence instant.
     *
     * Never returns the policy-level scalar as if it were the rate: a rules policy may pay a
     * different percentage in different windows, so the summary carries every real rate.
     *
     * @return array{enabled:bool,rates:list<int>,min:?int,max:?int,mixed:bool,rules:list<array<string,mixed>>}
     */
    public function effectiveBonusAt(string $occurrenceStartsAtUtc): array {
        $policy = $this->resolveAt(GoldenHourRule::GLOBAL_IRAN_KEY, $occurrenceStartsAtUtc);
        return GoldenHourRule::effectiveBonus($policy, $occurrenceStartsAtUtc);
    }

    /** Save one explicit, effective-dated policy version. */
    public function save(string $area, array $input): array {
        FinanceSupport::requireCapability(self::CAPABILITY);
        $defaults = $this->definitions();
        if (!isset($defaults[$area])) throw new \InvalidArgumentException('golden_hour_area_invalid');
        $actor = FinanceSupport::actor();
        $now = FinanceSupport::now();
        $current = $this->latest($area);
        // The zone is stored policy state. A saved version inherits the recorded zone; a brand-new
        // policy uses its area definition. No caller can move eligibility to another clock.
        if (!empty($current['configured'])) $input['stored_timezone'] = (string) $current['timezone'];
        $normalized = GoldenHourRule::normalizePolicy($area, $input, $defaults[$area]);
        if ($current['configured'] && $normalized['effective_from'] < (string) $current['effective_from']) {
            throw new \InvalidArgumentException('golden_hour_effective_from_before_current');
        }
        $same = $this->comparable($current);
        $next = $this->comparable($normalized);
        if ($current['configured'] && $same === $next) {
            return array('area'=>$area,'setting_id'=>(int) $current['setting_id'],'setting_version'=>(int) $current['setting_version'],'saved'=>true,'idempotent'=>true);
        }
        if ($current['configured'] && $normalized['effective_from'] === (string) $current['effective_from']) {
            throw new \InvalidArgumentException('golden_hour_effective_from_conflict');
        }
        $this->settings->begin();
        try {
            $existing = $this->settings->active($this->key($area), true);
            if ($existing) $this->settings->supersede((int) $existing->id, $now, $actor);
            $version = $this->settings->nextVersion($this->key($area));
            $normalized['setting_version'] = $version;
            $id = $this->settings->insert(array(
                'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
                'setting_key' => $this->key($area),
                'setting_type' => 'golden_hour_policy',
                'setting_value' => wp_json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'setting_version' => $version,
                'status' => 'active',
                'active_slot' => 1,
                'created_at' => $now,
                'created_by' => $actor,
                'updated_at' => $now,
                'updated_by' => $actor,
            ));
            $this->settings->audit($id, $this->key($area), 'golden_hour_policy_saved', $actor, $now, 'area=' . $area . ';prev=' . (int) ($current['setting_version'] ?? 0) . ';new=' . $this->auditShape($normalized));
            $this->settings->commit();
            $normalized['setting_id'] = $id;
            return array('area'=>$area,'setting_id'=>$id,'setting_version'=>$version,'saved'=>true,'idempotent'=>false) + $normalized;
        } catch (\Throwable $error) {
            $this->settings->rollback();
            throw $error;
        }
    }

    /**
     * Disable the policy by appending an explicit, effective-dated disabled version.
     *
     * No recorded version is removed or rewritten; the earlier versions keep resolving for the
     * instants they covered, and the disabled version covers every instant from its own start.
     */
    public function disable(string $area): array {
        FinanceSupport::requireCapability(self::CAPABILITY);
        $defaults = $this->definitions();
        if (!isset($defaults[$area])) throw new \InvalidArgumentException('golden_hour_area_invalid');
        $current = $this->latest($area);
        $from = FinanceSupport::now();
        if ($current['configured'] && (string) $current['effective_from'] >= $from) {
            // The pending version keeps its own instant; this closure starts one second after it.
            $from = gmdate('Y-m-d H:i:s', (int) strtotime((string) $current['effective_from'] . ' UTC') + 1);
        }
        return $this->save($area, array(
            'enabled' => '',
            'timezone' => (string) ($defaults[$area]['timezone'] ?? GoldenHourRule::GLOBAL_IRAN_TIMEZONE),
            'rules' => array(),
            'effective_from' => $from,
            'effective_until' => '',
        ));
    }

    public function preview(int $baseMinor, string $currency, string $area, array $input): string {
        $normalized = GoldenHourRule::normalizePolicy($area, $input, $this->definitions()[$area]);
        $rates = array();
        foreach ((array) ($normalized['rules'] ?? array()) as $rule) $rates[] = (int) ($rule['bonus_basis_points'] ?? 0);
        if ($rates === array()) $rates = array((int) $normalized['bonus_basis_points']);
        return GoldenHourRule::previewRangeText($baseMinor, $currency, $rates, (string) $normalized['timezone']);
    }

    private function key(string $area): string {
        return GoldenHourRule::POLICY_KEY_PREFIX . strtoupper($area);
    }

    private function decode(object $row, array $fallback): array {
        $decoded = json_decode((string) $row->setting_value, true);
        if (!is_array($decoded)) return $fallback;
        $decoded['area'] = (string) ($decoded['area'] ?? $fallback['area']);
        $decoded['label'] = (string) ($decoded['label'] ?? $fallback['label']);
        $decoded['enabled'] = !empty($decoded['enabled']);
        $decoded['timezone'] = (string) ($decoded['timezone'] ?? $fallback['timezone']);
        $decoded['weekdays'] = array_values(array_map('intval', (array) ($decoded['weekdays'] ?? $fallback['weekdays'])));
        $periods = $decoded['periods'] ?? ($fallback['periods'] ?? array());
        if (!is_array($periods) || $periods === array()) {
            $periods = array(array('start' => (string) ($decoded['start'] ?? $fallback['start']), 'end' => (string) ($decoded['end'] ?? $fallback['end'])));
        }
        $decoded['periods'] = array_values(array_map(static fn(array $period): array => array('start' => (string) $period['start'], 'end' => (string) $period['end']), $periods));
        $decoded['start'] = (string) ($decoded['periods'][0]['start'] ?? $fallback['start']);
        $decoded['end'] = (string) ($decoded['periods'][0]['end'] ?? $fallback['end']);
        $decoded['bonus_basis_points'] = (int) ($decoded['bonus_basis_points'] ?? 0);
        $decoded['rules_configured'] = !empty($decoded['rules_configured']);
        $rules = $decoded['rules'] ?? array();
        $decoded['rules'] = array();
        if (is_array($rules)) {
            foreach ($rules as $rule) {
                if (!is_array($rule)) continue;
                $decoded['rules'][] = array(
                    'weekdays' => array_values(array_map('intval', (array) ($rule['weekdays'] ?? array()))),
                    'start' => (string) ($rule['start'] ?? ''),
                    'end' => (string) ($rule['end'] ?? ''),
                    'bonus_basis_points' => (int) ($rule['bonus_basis_points'] ?? 0),
                    'effective_from' => (string) ($rule['effective_from'] ?? ($decoded['effective_from'] ?? $fallback['effective_from'])),
                );
            }
        }
        $decoded['effective_from'] = (string) ($decoded['effective_from'] ?? $fallback['effective_from']);
        $decoded['effective_until'] = isset($decoded['effective_until']) && $decoded['effective_until'] !== null ? (string) $decoded['effective_until'] : null;
        $decoded['configured'] = true;
        $decoded['setting_id'] = (int) ($row->id ?? 0);
        $decoded['setting_version'] = (int) ($row->setting_version ?? 0);
        $decoded['status'] = (string) ($row->status ?? '');
        $decoded['recorded_at'] = (string) ($row->created_at ?? '');
        $decoded['global'] = !empty($fallback['global']);
        return $decoded;
    }

    private function comparable(array $policy): array {
        return array(
            'enabled' => !empty($policy['enabled']),
            'timezone' => (string) $policy['timezone'],
            'weekdays' => array_values(array_map('intval', (array) $policy['weekdays'])),
            'periods' => array_values(array_map(static fn(array $period): array => array('start' => (string) $period['start'], 'end' => (string) $period['end']), (array) ($policy['periods'] ?? array()))),
            'start' => (string) $policy['start'],
            'end' => (string) $policy['end'],
            'rules' => array_values((array) ($policy['rules'] ?? array())),
            'rules_configured' => !empty($policy['rules_configured']),
            'bonus_basis_points' => (int) $policy['bonus_basis_points'],
            'effective_from' => (string) $policy['effective_from'],
            'effective_until' => $policy['effective_until'] === null ? null : (string) $policy['effective_until'],
        );
    }

    private function auditShape(array $policy): string {
        return 'enabled=' . (!empty($policy['enabled']) ? '1' : '0')
            . ',pct=' . number_format(((int) $policy['bonus_basis_points']) / 100, 2, '.', '')
            . ',tz=' . (string) $policy['timezone']
            . ',days=' . implode('', array_map('intval', (array) $policy['weekdays']))
            . ',periods=' . implode('|', array_map(static fn(array $period): string => $period['start'] . '-' . $period['end'], (array) ($policy['periods'] ?? array())))
            . ',rules=' . implode('|', array_map(static fn(array $rule): string => implode('', array_map('intval', (array) ($rule['weekdays'] ?? array()))) . ':' . (string) ($rule['start'] ?? '') . '-' . (string) ($rule['end'] ?? '') . '@' . (string) ($rule['bonus_basis_points'] ?? 0) . '/' . (string) ($rule['effective_from'] ?? ''), (array) ($policy['rules'] ?? array())))
            . ',rules_configured=' . (!empty($policy['rules_configured']) ? '1' : '0')
            . ',from=' . (string) $policy['effective_from']
            . ',until=' . ($policy['effective_until'] === null ? '' : (string) $policy['effective_until']);
    }
}
