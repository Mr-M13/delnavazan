<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceGoldenHourRepository;

/**
 * The single golden-hour compensation authority.
 *
 * The base amount always comes from the canonical Lesson finance snapshot. The dedicated immutable
 * golden-hour detail table supplements that snapshot with the committed bonus facts; it is not a
 * second rate or statement-total authority. A missing explicit Enrolment service area records base
 * pay with zero bonus when the global policy is disabled; a technical calculation or persistence
 * failure throws so the enclosing snapshot command rolls back and the Lesson remains Finance pending.
 */
final class GoldenHourPayService {
    public function __construct(
        private ?GoldenHourPolicyService $policies = null,
        private ?FinanceGoldenHourRepository $details = null,
        private ?FinanceFacts $facts = null,
        private ?TeacherRateService $rates = null,
        private ?FinanceRemunerationAgreementService $agreements = null
    ) {
        $this->policies ??= new GoldenHourPolicyService();
        $this->details ??= new FinanceGoldenHourRepository();
        $this->facts ??= new FinanceFacts();
        $this->rates ??= new TeacherRateService();
        $this->agreements ??= new FinanceRemunerationAgreementService(null, $this->facts);
    }

    /**
     * Capture the detail for one canonical snapshot version inside the snapshot command transaction.
     *
     * @return array<string,mixed>
     */
    public function captureForSnapshot(
        int $lessonId,
        int $snapshotId,
        array $context,
        int $baseAmountMinor,
        string $currency,
        object $rate,
        int $actor,
        string $now,
        string $commandDigest,
        int $correctionId = 0,
        ?object $agreement = null
    ): array {
        $existing = $this->details->bySnapshotVersion($snapshotId, $correctionId);
        if ($existing) return $this->decode($existing);
        if ($agreement === null) $agreement = $this->resolveAgreement($context, (string) $context['occurrence_starts_at_utc']);
        $resolved = $this->resolve($context, $baseAmountMinor, $currency, $agreement);
        $data = array(
            'snapshot_id' => $snapshotId,
            'snapshot_correction_id' => $correctionId,
            'snapshot_version_reference' => $this->versionReference($snapshotId, $correctionId),
            'lesson_id' => $lessonId,
            'policy_setting_id' => $resolved['policy_setting_id'],
            'policy_setting_version' => $resolved['policy_setting_version'],
            'policy_effective_from' => $resolved['policy_effective_from'],
            'policy_effective_until' => $resolved['policy_effective_until'],
            'global_policy_setting_id' => $resolved['global_policy_setting_id'],
            'global_policy_setting_version' => $resolved['global_policy_setting_version'],
            'global_policy_effective_from' => $resolved['global_policy_effective_from'],
            'global_policy_effective_until' => $resolved['global_policy_effective_until'],
            'global_policy_timezone' => $resolved['global_policy_timezone'],
            'service_area_key' => $resolved['area'],
            'policy_timezone' => $resolved['timezone'],
            'lesson_starts_at_utc' => (string) $context['occurrence_starts_at_utc'],
            'lesson_ends_at_utc' => (string) $context['occurrence_ends_at_utc'],
            'base_amount_minor' => $baseAmountMinor,
            'currency' => $currency,
            'eligible_seconds' => (int) $resolved['eligible_seconds'],
            'eligible_minutes' => (int) $resolved['eligible_minutes'],
            'window_breakdown' => wp_json_encode($resolved['breakdown'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'window_definitions' => wp_json_encode($resolved['window_definitions'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'total_bonus_minor' => (int) $resolved['bonus_minor'],
            'committed_total_minor' => (int) $resolved['total_minor'],
            'calculation_version' => GoldenHourRule::RULE_VERSION,
            'calculation_outcome' => (string) $resolved['outcome'],
            'review_reason' => $resolved['review_reason'],
            'agreement_id' => $resolved['agreement_id'],
            'agreement_version' => (int) $resolved['agreement_version'],
            'agreement_base_rate_amount_minor' => $resolved['agreement_base_rate_amount_minor'],
            'agreement_golden_hour_treatment' => $resolved['agreement_golden_hour_treatment'],
            'agreement_golden_hour_basis_points' => $resolved['agreement_golden_hour_basis_points'],
            'created_at' => $now,
            'created_by' => $actor,
        );
        $id = $this->details->insertDetail($data);
        $data['id'] = $id;
        FinanceSupport::audit('finance_golden_hour_details', $id, 'golden_hour_detail_committed', $actor, $commandDigest, null, $now, substr($commandDigest, 0, 190));
        return $this->decode((object) $data);
    }

    /** The effective committed detail of a Lesson, or null when no bonus detail exists. */
    public function details(int $lessonId): ?array {
        $row = $this->details->byLessonEffectiveChecked($lessonId);
        return $row ? $this->decode($row) : null;
    }

    /** The detail of one canonical snapshot version. */
    public function detailsForVersion(int $snapshotId, int $correctionId = 0): ?array {
        $row = $this->details->bySnapshotVersionChecked($snapshotId, $correctionId);
        return $row ? $this->decode($row) : null;
    }

    /**
     * The final payable amount under the one canonical projection.
     *
     * @return array{total_minor:int,bonus_minor:int,base_minor:int,currency:string,golden:?array}
     */
    public function committedTotal(int $lessonId, int $baseAmountMinor, string $currency, ?int $snapshotId = null, ?int $correctionId = null): array {
        $detail = $snapshotId === null
            ? $this->details($lessonId)
            : $this->detailsForVersion($snapshotId, $correctionId ?? 0);
        if ($detail === null || (int) $detail['lesson_id'] !== $lessonId) {
            return array('total_minor'=>$baseAmountMinor,'bonus_minor'=>0,'base_minor'=>$baseAmountMinor,'currency'=>$currency,'golden'=>null);
        }
        $detailBase = (int) ($detail['base_amount_minor'] ?? -1);
        $total = (int) ($detail['committed_total_minor'] ?? $baseAmountMinor);
        $bonus = (int) ($detail['total_bonus_minor'] ?? 0);
        if ((string) ($detail['currency'] ?? $currency) !== $currency || $detailBase !== $baseAmountMinor || $total !== $baseAmountMinor + $bonus || $total < $baseAmountMinor) {
            // A corrupt or currency/base-mismatched detail never changes the authoritative base pay.
            return array('total_minor'=>$baseAmountMinor,'bonus_minor'=>0,'base_minor'=>$baseAmountMinor,'currency'=>$currency,'golden'=>null);
        }
        return array('total_minor'=>$total,'bonus_minor'=>$bonus,'base_minor'=>$baseAmountMinor,'currency'=>$currency,'golden'=>$detail);
    }

    /**
     * Audited correction: append a new detail for the correction snapshot version. The base detail
     * and every earlier version remain untouched. A pre-feature snapshot without a detail is never
     * backfilled.
     */
    public function correctBase(int $lessonId, int $snapshotId, int $correctionId, int $correctedBaseMinor, string $currency, int $actor, string $now): void {
        if ($correctionId < 1) throw new \InvalidArgumentException('golden_hour_correction_required');
        $existing = $this->details->bySnapshotVersion($snapshotId, $correctionId);
        if ($existing) return;
        $base = $this->details->bySnapshotVersion($snapshotId, 0);
        if (!$base) return;
        $baseData = $this->decode($base);
        if ((string) ($baseData['currency'] ?? '') !== $currency) throw new \RuntimeException('golden_hour_currency_mismatch');
        $calculation = self::recordedCalculation($baseData, $correctedBaseMinor);
        $data = array(
            'snapshot_id' => $snapshotId,
            'snapshot_correction_id' => $correctionId,
            'snapshot_version_reference' => $this->versionReference($snapshotId, $correctionId),
            'lesson_id' => $lessonId,
            'policy_setting_id' => $baseData['policy_setting_id'] ?? null,
            'policy_setting_version' => (int) ($baseData['policy_setting_version'] ?? 0),
            'policy_effective_from' => $baseData['policy_effective_from'] ?? null,
            'policy_effective_until' => $baseData['policy_effective_until'] ?? null,
            'global_policy_setting_id' => $baseData['global_policy_setting_id'] ?? null,
            'global_policy_setting_version' => (int) ($baseData['global_policy_setting_version'] ?? 0),
            'global_policy_effective_from' => $baseData['global_policy_effective_from'] ?? null,
            'global_policy_effective_until' => $baseData['global_policy_effective_until'] ?? null,
            'global_policy_timezone' => $baseData['global_policy_timezone'] ?? null,
            'service_area_key' => $baseData['service_area_key'] ?? null,
            'policy_timezone' => $baseData['policy_timezone'] ?? null,
            'lesson_starts_at_utc' => (string) $baseData['lesson_starts_at_utc'],
            'lesson_ends_at_utc' => (string) $baseData['lesson_ends_at_utc'],
            'base_amount_minor' => $correctedBaseMinor,
            'currency' => $currency,
            'eligible_seconds' => (int) $calculation['eligible_seconds'],
            'eligible_minutes' => (int) $calculation['eligible_minutes'],
            'window_breakdown' => wp_json_encode($calculation['breakdown'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'window_definitions' => $calculation['window_definitions'] === null ? null : wp_json_encode($calculation['window_definitions'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'total_bonus_minor' => (int) $calculation['bonus_minor'],
            'committed_total_minor' => (int) $calculation['total_minor'],
            'calculation_version' => GoldenHourRule::RULE_VERSION,
            'calculation_outcome' => (string) $calculation['outcome'],
            'review_reason' => $calculation['review_reason'],
            'agreement_id' => $baseData['agreement_id'] ?? null,
            'agreement_version' => (int) ($baseData['agreement_version'] ?? 0),
            'agreement_base_rate_amount_minor' => $baseData['agreement_base_rate_amount_minor'] ?? null,
            'agreement_golden_hour_treatment' => $baseData['agreement_golden_hour_treatment'] ?? null,
            'agreement_golden_hour_basis_points' => $baseData['agreement_golden_hour_basis_points'] ?? null,
            'created_at' => $now,
            'created_by' => $actor,
        );
        $id = $this->details->insertDetail($data);
        FinanceSupport::audit('finance_golden_hour_details', $id, 'golden_hour_detail_corrected', $actor, 'correction:'.$correctionId, null, $now, 'snapshot='.$snapshotId);
    }

    /**
     * Read-only map for a Teacher's own schedule: committed details when compensation is committed,
     * otherwise an explicitly estimated preview from the same calculator and rate authority.
     *
     * @param list<int> $lessonIds
     * @return array<int,array<string,mixed>>
     */
    public function forLessonIds(array $lessonIds, ?string $teacherTimezone = null): array {
        $out = array();
        foreach (array_values(array_unique(array_filter(array_map('intval', $lessonIds), static fn(int $id): bool => $id > 0))) as $lessonId) {
            $committed = $this->details($lessonId);
            if ($committed !== null) {
                $out[$lessonId] = $this->presentation($committed, 'committed', $teacherTimezone);
                continue;
            }
            $estimate = $this->estimate($lessonId);
            if ($estimate !== null) $out[$lessonId] = $this->presentation($estimate, 'estimated', $teacherTimezone);
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    private function estimate(int $lessonId): ?array {
        try {
            $context = $this->facts->context($lessonId);
            if (!empty($context['finalised'])) return null;
            $instant = (string) $context['occurrence_starts_at_utc'];
            $agreement = $this->resolveAgreement($context, $instant);
            if (!$this->policies->anyEnabledAt($instant) && $agreement === null) return null;
            $resolution = $this->rates->resolveFor((int) $context['teacher_id'], (int) $context['course_id'], $instant);
            if (empty($resolution['resolved'])) return null;
            $rate = $resolution['rate'];
            $baseAmount = (int) $rate->amount_minor;
            if ($agreement !== null && $agreement->base_rate_amount_minor !== null) {
                if ((string) $agreement->base_rate_currency !== (string) $rate->currency) return null;
                $baseAmount = (int) $agreement->base_rate_amount_minor;
            }
            $resolved = $this->resolve($context, $baseAmount, (string) $rate->currency, $agreement);
            return array(
                'lesson_id' => $lessonId,
                'snapshot_id' => null,
                'snapshot_correction_id' => 0,
                'base_amount_minor' => $baseAmount,
                'currency' => (string) $rate->currency,
                'lesson_starts_at_utc' => (string) $context['occurrence_starts_at_utc'],
                'lesson_ends_at_utc' => (string) $context['occurrence_ends_at_utc'],
                'policy_setting_version' => $resolved['policy_setting_version'],
                'policy_effective_from' => $resolved['policy_effective_from'],
                'policy_effective_until' => $resolved['policy_effective_until'],
                'global_policy_setting_id' => $resolved['global_policy_setting_id'],
                'global_policy_setting_version' => $resolved['global_policy_setting_version'],
                'global_policy_effective_from' => $resolved['global_policy_effective_from'],
                'global_policy_effective_until' => $resolved['global_policy_effective_until'],
                'global_policy_timezone' => $resolved['global_policy_timezone'],
                'service_area_key' => $resolved['area'],
                'policy_timezone' => $resolved['timezone'],
                'window_definitions' => $resolved['window_definitions'],
                'eligible_seconds' => $resolved['eligible_seconds'],
                'eligible_minutes' => $resolved['eligible_minutes'],
                'window_breakdown' => $resolved['breakdown'],
                'total_bonus_minor' => $resolved['bonus_minor'],
                'committed_total_minor' => $resolved['total_minor'],
                'calculation_outcome' => $resolved['outcome'],
                'review_reason' => $resolved['review_reason'],
                'base_rate_source' => $this->rateSource($rate),
                'agreement_id' => $resolved['agreement_id'],
                'agreement_version' => (int) $resolved['agreement_version'],
                'agreement_base_rate_amount_minor' => $resolved['agreement_base_rate_amount_minor'],
                'agreement_golden_hour_treatment' => $resolved['agreement_golden_hour_treatment'],
                'agreement_golden_hour_basis_points' => $resolved['agreement_golden_hour_basis_points'],
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed>|null */
    private function resolveAgreement(array $context, string $occurrence): ?object {
        $studentId = (int) ($context['student_id'] ?? 0);
        $teacherId = (int) ($context['teacher_id'] ?? 0);
        $courseId = (int) ($context['course_id'] ?? 0);
        if ($studentId < 1 || $teacherId < 1 || $occurrence === '' || !GoldenHourRule::utc($occurrence)) return null;
        $resolved = $this->agreements->resolveFor($studentId, $teacherId, $courseId, $occurrence);
        return !empty($resolved['resolved']) ? $resolved['agreement'] : null;
    }

    /** @return array<string,mixed> */
    private function resolve(array $context, int $baseAmountMinor, string $currency, ?object $agreement = null): array {
        $occurrence = (string) $context['occurrence_starts_at_utc'];
        $policy = $this->policies->resolveAt(GoldenHourRule::GLOBAL_IRAN_KEY, $occurrence);
        $resolved = array(
            'area' => null,
            'timezone' => null,
            'policy_setting_id' => null,
            'policy_setting_version' => 0,
            'policy_effective_from' => null,
            'policy_effective_until' => null,
            'global_policy_setting_id' => $policy['setting_id'] === null ? null : (int) $policy['setting_id'],
            'global_policy_setting_version' => (int) $policy['setting_version'],
            'global_policy_effective_from' => (string) $policy['effective_from'],
            'global_policy_effective_until' => $policy['effective_until'],
            'global_policy_timezone' => (string) $policy['timezone'],
            'eligible_seconds' => 0,
            'eligible_minutes' => 0,
            'bonus_minor' => 0,
            'total_minor' => $baseAmountMinor,
            'breakdown' => array(),
            'window_definitions' => array(),
            'outcome' => GoldenHourRule::OUTCOME_DISABLED,
            'review_reason' => null,
            'agreement_id' => $agreement ? (int) $agreement->id : null,
            'agreement_version' => $agreement ? (int) $agreement->agreement_version : 0,
            'agreement_base_rate_amount_minor' => $agreement && $agreement->base_rate_amount_minor !== null ? (int) $agreement->base_rate_amount_minor : null,
            'agreement_golden_hour_treatment' => $agreement ? (string) $agreement->golden_hour_treatment : null,
            'agreement_golden_hour_basis_points' => $agreement && $agreement->golden_hour_basis_points !== null ? (int) $agreement->golden_hour_basis_points : null,
        );
        if (empty($policy['enabled'])) return $resolved;
        // The same per-window rows drive enablement, presentation and this pay calculation. A
        // policy-level scalar is never the rate: a 0% first row must not hide a later paying row.
        $effective = GoldenHourRule::effectiveBonus($policy, $occurrence);
        if (!$effective['enabled']) {
            $resolved['outcome'] = GoldenHourRule::OUTCOME_ZERO;
            return $resolved;
        }
        $treatment = $agreement ? (string) $agreement->golden_hour_treatment : 'inherit';
        $overridePoints = $agreement && $agreement->golden_hour_basis_points !== null ? (int) $agreement->golden_hour_basis_points : null;
        $windows = array();
        foreach ($effective['rules'] as $rule) {
            $basisPoints = (int) ($rule['bonus_basis_points'] ?? 0);
            if ($treatment === 'override' && $overridePoints !== null) $basisPoints = $overridePoints;
            if ($basisPoints <= 0) continue;
            $windows[] = array(
                'source' => GoldenHourRule::GLOBAL_IRAN_KEY,
                'timezone' => (string) $policy['timezone'],
                'weekdays' => array_values(array_map('intval', (array) ($rule['weekdays'] ?? array()))),
                'start' => (string) ($rule['start'] ?? ''),
                'end' => (string) ($rule['end'] ?? ''),
                'bonus_basis_points' => $basisPoints,
            );
        }
        $policyLabel = 'policy version ' . (int) $policy['setting_version'];
        // The same validated shape is stored, corrected and presented. A policy row that cannot name
        // a real window refuses the capture instead of committing a zero or unreadable bonus.
        $windows = GoldenHourWindowDefinition::normalizeList($windows, $policyLabel, (string) $policy['timezone']);
        $resolved['window_definitions'] = $windows;
        if ($treatment === 'suppress' || ($treatment === 'override' && $overridePoints === 0)) {
            $resolved['outcome'] = GoldenHourRule::OUTCOME_AGREEMENT_SUPPRESSED;
            return $resolved;
        }
        if ($windows === array()) {
            $resolved['outcome'] = GoldenHourRule::OUTCOME_ZERO;
            return $resolved;
        }
        $calculation = GoldenHourCalculator::calculate($baseAmountMinor, $occurrence, (string) $context['occurrence_ends_at_utc'], $windows, (string) $policy['timezone'], $policyLabel);
        $resolved['eligible_seconds'] = (int) $calculation['eligible_seconds'];
        $resolved['eligible_minutes'] = (int) $calculation['eligible_minutes'];
        $resolved['bonus_minor'] = (int) $calculation['bonus_minor'];
        $resolved['total_minor'] = (int) $calculation['total_minor'];
        $resolved['breakdown'] = (array) $calculation['breakdown'];
        $resolved['outcome'] = $resolved['eligible_seconds'] > 0 ? GoldenHourRule::OUTCOME_APPLIED : GoldenHourRule::OUTCOME_NO_OVERLAP;
        return $resolved;
    }

    /**
     * Recalculate a committed detail against its recorded window definitions.
     *
     * This is the only calculation a correction may run, and it is pure so the refusal it raises is
     * provable without a database. The recorded definition list is the authority: a definition that
     * is blank or malformed is refused with one controlled code that names the policy version and the
     * window, never a raw date-parsing error and never a silent zero. Only a detail that already
     * recorded zero eligible seconds may restate zero bonus without a readable window, because the
     * recorded facts then fix the answer on their own.
     *
     * @return array{bonus_minor:int,total_minor:int,eligible_minutes:int,eligible_seconds:int,breakdown:array,window_definitions:?array,outcome:string,review_reason:?string}
     */
    public static function recordedCalculation(array $recorded, int $baseAmountMinor, string $policyLabel = ''): array {
        if ($policyLabel === '') {
            $policyLabel = 'policy version ' . (int) ($recorded['policy_setting_version'] ?? 0)
                . ' (global version ' . (int) ($recorded['global_policy_setting_version'] ?? 0) . ')';
        }
        $raw = $recorded['window_definitions'] ?? null;
        if (is_string($raw)) {
            $decoded = $raw === '' ? null : json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }
        $treatment = (string) ($recorded['agreement_golden_hour_treatment'] ?? '');
        $overridePoints = $recorded['agreement_golden_hour_basis_points'] ?? null;
        if ($treatment === 'suppress' || ($treatment === 'override' && $overridePoints !== null && (int) $overridePoints === 0)) {
            return array('bonus_minor'=>0,'total_minor'=>$baseAmountMinor,'eligible_minutes'=>0,'eligible_seconds'=>0,'breakdown'=>array(),'window_definitions'=>is_array($raw)?$raw:null,'outcome'=>GoldenHourRule::OUTCOME_AGREEMENT_SUPPRESSED,'review_reason'=>null);
        }
        if ($treatment === 'override' && $overridePoints !== null && is_array($raw)) {
            $raw = array_map(static function ($window) use ($overridePoints) {
                if (is_array($window)) $window['bonus_basis_points'] = (int) $overridePoints;
                return $window;
            }, $raw);
        }
        if (!is_array($raw)) {
            // The record cannot name the window it was calculated from. If it also recorded no
            // eligible second, the recorded facts alone fix the corrected bonus at zero.
            if ((int) ($recorded['eligible_seconds'] ?? 0) === 0) {
                return array('bonus_minor'=>0,'total_minor'=>$baseAmountMinor,'eligible_minutes'=>0,'eligible_seconds'=>0,'breakdown'=>array(),'window_definitions'=>null,'outcome'=>(string) ($recorded['calculation_outcome'] ?? GoldenHourRule::OUTCOME_NO_OVERLAP),'review_reason'=>$recorded['review_reason'] ?? null);
            }
            throw new FinanceRefusalException(
                GoldenHourWindowDefinition::REFUSAL_CODE,
                'Golden-hour ' . $policyLabel . ' records eligible time but no readable window definition; correct the recorded policy before this bonus is recalculated.',
                array('policy' => $policyLabel, 'window' => 0, 'shape' => '<missing>', 'problem' => 'definition_missing')
            );
        }
        $windows = GoldenHourWindowDefinition::normalizeList($raw, $policyLabel, (string) ($recorded['policy_timezone'] ?? ''));
        if ($windows === array()) {
            return array('bonus_minor'=>0,'total_minor'=>$baseAmountMinor,'eligible_minutes'=>0,'eligible_seconds'=>0,'breakdown'=>array(),'window_definitions'=>array(),'outcome'=>(string) ($recorded['calculation_outcome'] ?? GoldenHourRule::OUTCOME_NO_OVERLAP),'review_reason'=>$recorded['review_reason'] ?? null);
        }
        $calculation = GoldenHourCalculator::calculate(
            $baseAmountMinor,
            (string) $recorded['lesson_starts_at_utc'],
            (string) $recorded['lesson_ends_at_utc'],
            $windows,
            (string) ($windows[0]['timezone'] ?? GoldenHourRule::GLOBAL_IRAN_TIMEZONE),
            $policyLabel
        );
        return array(
            'bonus_minor' => (int) $calculation['bonus_minor'],
            'total_minor' => (int) $calculation['total_minor'],
            'eligible_minutes' => (int) $calculation['eligible_minutes'],
            'eligible_seconds' => (int) $calculation['eligible_seconds'],
            'breakdown' => (array) $calculation['breakdown'],
            'window_definitions' => $windows,
            'outcome' => (int) $calculation['eligible_seconds'] > 0 ? GoldenHourRule::OUTCOME_APPLIED : GoldenHourRule::OUTCOME_NO_OVERLAP,
            'review_reason' => $recorded['review_reason'] ?? null,
        );
    }

    private function decode(object $row): array {
        $breakdown = json_decode((string) ($row->window_breakdown ?? '[]'), true);
        $breakdown = is_array($breakdown) ? $breakdown : array();
        // A missing or unparseable definition is not an empty list: the correction path must refuse
        // it (or restate a recorded zero) instead of recalculating against an invented window.
        $recordedDefinitions = $row->window_definitions ?? null;
        $windowDefinitions = null;
        if (is_array($recordedDefinitions)) {
            $windowDefinitions = $recordedDefinitions;
        } elseif ($recordedDefinitions !== null && (string) $recordedDefinitions !== '') {
            $decoded = json_decode((string) $recordedDefinitions, true);
            $windowDefinitions = is_array($decoded) ? $decoded : null;
        }
        $highest = 0;
        foreach ($breakdown as $group) $highest = max($highest, (int) ($group['basis_points'] ?? 0));
        return array(
            'id' => isset($row->id) ? (int) $row->id : null,
            'snapshot_id' => (int) ($row->snapshot_id ?? 0),
            'snapshot_correction_id' => (int) ($row->snapshot_correction_id ?? 0),
            'snapshot_version_reference' => (string) ($row->snapshot_version_reference ?? ''),
            'lesson_id' => (int) ($row->lesson_id ?? 0),
            'policy_setting_id' => isset($row->policy_setting_id) && $row->policy_setting_id !== null ? (int) $row->policy_setting_id : null,
            'policy_setting_version' => (int) ($row->policy_setting_version ?? 0),
            'policy_effective_from' => $row->policy_effective_from ?? null,
            'policy_effective_until' => $row->policy_effective_until ?? null,
            'global_policy_setting_id' => isset($row->global_policy_setting_id) && $row->global_policy_setting_id !== null ? (int) $row->global_policy_setting_id : null,
            'global_policy_setting_version' => (int) ($row->global_policy_setting_version ?? 0),
            'global_policy_effective_from' => $row->global_policy_effective_from ?? null,
            'global_policy_effective_until' => $row->global_policy_effective_until ?? null,
            'global_policy_timezone' => $row->global_policy_timezone ?? null,
            'service_area_key' => $row->service_area_key ?? null,
            'policy_timezone' => $row->policy_timezone ?? null,
            'lesson_starts_at_utc' => (string) ($row->lesson_starts_at_utc ?? ''),
            'lesson_ends_at_utc' => (string) ($row->lesson_ends_at_utc ?? ''),
            'base_amount_minor' => (int) ($row->base_amount_minor ?? 0),
            'currency' => (string) ($row->currency ?? ''),
            'eligible_seconds' => (int) ($row->eligible_seconds ?? 0),
            'eligible_minutes' => (int) ($row->eligible_minutes ?? 0),
            'window_breakdown' => $breakdown,
            'window_definitions' => $windowDefinitions,
            'highest_basis_points' => $highest,
            'total_bonus_minor' => (int) ($row->total_bonus_minor ?? 0),
            'committed_total_minor' => (int) ($row->committed_total_minor ?? 0),
            'calculation_version' => (string) ($row->calculation_version ?? ''),
            'calculation_outcome' => (string) ($row->calculation_outcome ?? ''),
            'review_reason' => $row->review_reason ?? null,
            'agreement_id' => isset($row->agreement_id) && $row->agreement_id !== null ? (int) $row->agreement_id : null,
            'agreement_version' => (int) ($row->agreement_version ?? 0),
            'agreement_base_rate_amount_minor' => isset($row->agreement_base_rate_amount_minor) && $row->agreement_base_rate_amount_minor !== null ? (int) $row->agreement_base_rate_amount_minor : null,
            'agreement_golden_hour_treatment' => isset($row->agreement_golden_hour_treatment) && $row->agreement_golden_hour_treatment !== null && $row->agreement_golden_hour_treatment !== '' ? (string) $row->agreement_golden_hour_treatment : null,
            'agreement_golden_hour_basis_points' => isset($row->agreement_golden_hour_basis_points) && $row->agreement_golden_hour_basis_points !== null ? (int) $row->agreement_golden_hour_basis_points : null,
            'created_at' => (string) ($row->created_at ?? ''),
            'created_by' => (int) ($row->created_by ?? 0),
        );
    }

    private function presentation(array $data, string $status, ?string $teacherTimezone = null): array {
        $breakdown = (array) ($data['window_breakdown'] ?? array());
        $windowDefinitions = (array) ($data['window_definitions'] ?? array());
        $highest = 0;
        foreach ($breakdown as $group) $highest = max($highest, (int) ($group['basis_points'] ?? 0));
        $duration = 0;
        if (!empty($data['lesson_starts_at_utc']) && !empty($data['lesson_ends_at_utc'])) {
            $duration = max(0, (int) round((strtotime((string) $data['lesson_ends_at_utc'] . ' UTC') - strtotime((string) $data['lesson_starts_at_utc'] . ' UTC')) / 60));
        }
        return array(
            'lesson_id' => (int) ($data['lesson_id'] ?? 0),
            'status' => $status,
            'snapshot_id' => isset($data['snapshot_id']) && $data['snapshot_id'] !== null ? (int) $data['snapshot_id'] : null,
            'snapshot_correction_id' => (int) ($data['snapshot_correction_id'] ?? 0),
            'base_amount_minor' => (int) ($data['base_amount_minor'] ?? 0),
            'bonus_amount_minor' => (int) ($data['total_bonus_minor'] ?? 0),
            'total_amount_minor' => (int) ($data['committed_total_minor'] ?? 0),
            'bonus_basis_points' => $highest,
            'eligible_minutes' => (int) ($data['eligible_minutes'] ?? 0),
            'duration_minutes' => $duration,
            'currency' => (string) ($data['currency'] ?? ''),
            'area' => $data['service_area_key'] ?? null,
            'area_label' => isset($data['service_area_key']) && $data['service_area_key'] !== null
                ? (string) (GoldenHourRule::defaults()[$data['service_area_key']]['label'] ?? $data['service_area_key'])
                : null,
            'timezone' => $data['policy_timezone'] ?? null,
            'window_breakdown' => $breakdown,
            'window_definitions' => $windowDefinitions,
            'teacher_window_display' => $this->teacherWindowDisplay($windowDefinitions, (string) ($data['lesson_starts_at_utc'] ?? ''), $teacherTimezone),
            'global_policy_setting_version' => (int) ($data['global_policy_setting_version'] ?? 0),
            'global_policy_timezone' => $data['global_policy_timezone'] ?? null,
            'review_reason' => $data['review_reason'] ?? null,
            'review_text' => ($data['review_reason'] ?? null) !== null ? GoldenHourRule::REVIEW_TEXT : null,
            'policy_setting_version' => (int) ($data['policy_setting_version'] ?? 0),
            'policy_effective_from' => $data['policy_effective_from'] ?? null,
            'policy_effective_until' => $data['policy_effective_until'] ?? null,
            'base_rate_source' => (string) ($data['base_rate_source'] ?? 'unknown'),
            'agreement_id' => $data['agreement_id'] ?? null,
            'agreement_version' => (int) ($data['agreement_version'] ?? 0),
            'agreement_base_rate_amount_minor' => $data['agreement_base_rate_amount_minor'] ?? null,
            'agreement_golden_hour_treatment' => $data['agreement_golden_hour_treatment'] ?? null,
            'agreement_golden_hour_basis_points' => $data['agreement_golden_hour_basis_points'] ?? null,
        );
    }

    /** Display the applied policy windows in the teacher's own timezone for their schedule. */
    private function teacherWindowDisplay(array $windows, string $lessonStartsAtUtc, ?string $teacherTimezone): string {
        if ($windows === array() || $lessonStartsAtUtc === '') return '';
        // A stored definition that is not a readable window is never presented as one: the pay paths
        // refuse it, and the display skips it instead of inventing a window.
        if (!GoldenHourRule::utc($lessonStartsAtUtc)) return '';
        $utc = new \DateTimeZone('UTC');
        $lesson = new \DateTimeImmutable($lessonStartsAtUtc, $utc);
        $teacherZone = null;
        if ($teacherTimezone !== null && in_array($teacherTimezone, timezone_identifiers_list(), true)) {
            $teacherZone = new \DateTimeZone($teacherTimezone);
        }
        $items = array();
        foreach ($windows as $window) {
            // The same validated shape the calculator and the projection use.
            if (!GoldenHourWindowDefinition::complete($window)) continue;
            $zone = new \DateTimeZone((string) $window['timezone']);
            $date = $lesson->setTimezone($zone)->format('Y-m-d');
            $startTime = (string) ($window['start'] ?? '');
            $endTime = (string) ($window['end'] ?? '');
            // The same resolver the calculator uses: a spring-forward gap cannot present a window
            // that will not pay, and the repeated fall-back hour is anchored once.
            foreach (GoldenHourWindowResolver::forLocalDate($date, $startTime, $endTime, $zone) as $interval) {
                $start = new \DateTimeImmutable('@'.$interval['start']);
                $end = new \DateTimeImmutable('@'.$interval['end']);
                // The Teacher presentation intentionally shows only their own local clock.
                if ($teacherZone !== null) {
                    $teacherStart = $start->setTimezone($teacherZone);
                    $teacherEnd = $end->setTimezone($teacherZone);
                    $items[] = $teacherStart->format('H:i') . '–' . $teacherEnd->format('H:i') . ' ' . $teacherTimezone;
                }
            }
        }
        return implode('; ', array_values(array_unique($items)));
    }

    private function versionReference(int $snapshotId, int $correctionId): string {
        return 'S' . $snapshotId . ':C' . $correctionId;
    }

    private function rateSource(object $rate): string {
        $origin = isset($rate->rate_origin) ? (string) $rate->rate_origin : '';
        return in_array($origin, array('global_inherited','explicit'), true) ? $origin : 'legacy_or_unknown';
    }
}
