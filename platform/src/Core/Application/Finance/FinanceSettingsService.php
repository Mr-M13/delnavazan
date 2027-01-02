<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney;
use Delnavazan\Platform\Core\Application\Finance\Statements\StatementTemplateRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceSettingsRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Consolidates finance presentation defaults and the Toman teacher-rate default.
 *
 * The teacher global rate is a default, not a second compensation model. Applying it
 * materialises effective-dated per-Teacher rate rows through the existing
 * TeacherRateService; a teacher-scope explicit rate is recorded separately and marks that
 * Teacher as overridden, so a later global default change does not overwrite it. A
 * course-specific rate is recorded separately and keeps precedence for its Course without
 * blocking the teacher-scope global default. A rate is never materialised before the
 * Teacher's recorded onboarding activation instant.
 */
final class FinanceSettingsService {
    public const TEMPLATE_KEY = 'STATEMENT_TEMPLATE_V1';
    public const TEACHER_GLOBAL_RATE_KEY = 'TEACHER_GLOBAL_RATE_TOMAN_V1';
    public const TEACHER_OVERRIDES_KEY = 'TEACHER_RATE_OVERRIDE_IDS_V1';
    public const MANAGE_TEMPLATE_CAPABILITY = 'dzn_manage_finance_statements';
    public const MANAGE_TEACHER_RATE_CAPABILITY = 'dzn_manage_teacher_rates';
    public const TEACHER_CURRENCY = 'TOM';

    /** The controlled reasons an override marker may record; never free text. */
    public const OVERRIDE_REASONS = array('explicit_teacher_rate', 'existing_rate_preserved');

    public function __construct(
        private ?FinanceSettingsRepository $repository = null,
        private ?TeacherRateService $rates = null,
        private ?FinanceRemunerationAgreementService $agreements = null
    ) {
        $this->repository ??= new FinanceSettingsRepository();
        $this->rates ??= new TeacherRateService();
        $this->agreements ??= new FinanceRemunerationAgreementService();
    }

    public function template(): array {
        $row = $this->repository->active(self::TEMPLATE_KEY);
        if (!$row) return $this->withApprovedLogo(StatementTemplateRule::defaultTemplate());
        $decoded = json_decode((string) $row->setting_value, true);
        $template = is_array($decoded) ? StatementTemplateRule::sanitizeTemplate($decoded) : StatementTemplateRule::defaultTemplate();
        $template['template_version'] = (int) $row->setting_version;
        return $this->withApprovedLogo($template);
    }

    /**
     * Use the academy's approved theme logo when no custom logo was recorded.
     *
     * The template remains editable; this only supplies the delivered default. Existing saved
     * templates keep their own https URL.
     *
     * @param array<string,mixed> $template
     * @return array<string,mixed>
     */
    private function withApprovedLogo(array $template): array {
        if (trim((string) ($template['logo_url'] ?? '')) !== '') return $template;
        if (!function_exists('get_theme_file_uri')) return $template;
        $url = (string) get_theme_file_uri('assets/images/delnavazan-logo.png');
        if ($url === '') return $template;
        if (function_exists('set_url_scheme')) $url = (string) set_url_scheme($url, 'https');
        if (preg_match('~^https://~i', $url) === 1) $template['logo_url'] = $url;
        return $template;
    }

    public function saveTemplate(array $input): array {
        FinanceSupport::requireCapability(self::MANAGE_TEMPLATE_CAPABILITY);
        $template = StatementTemplateRule::sanitizeTemplate($input);
        return $this->store(self::TEMPLATE_KEY, 'statement_template', $template);
    }

    public function resetTemplate(): array {
        FinanceSupport::requireCapability(self::MANAGE_TEMPLATE_CAPABILITY);
        return $this->store(self::TEMPLATE_KEY, 'statement_template', StatementTemplateRule::defaultTemplate());
    }

    public function globalTeacherRate(): ?array {
        $row = $this->repository->active(self::TEACHER_GLOBAL_RATE_KEY);
        if (!$row) return null;
        $decoded = json_decode((string) $row->setting_value, true);
        if (!is_array($decoded)) return null;
        $amount = (int) ($decoded['amount_minor'] ?? 0);
        return array(
            'amount_minor' => $amount,
            'currency' => self::TEACHER_CURRENCY,
            'display' => PricingMoney::fromMinor($amount, self::TEACHER_CURRENCY),
            'effective_from' => (string) ($decoded['effective_from'] ?? ''),
            'applied_teachers' => (int) ($decoded['applied_teachers'] ?? 0),
            'errors' => (array) ($decoded['errors'] ?? array()),
            'setting_version' => (int) $row->setting_version,
        );
    }

    /**
     * Save the Toman global teacher-rate default and apply it to every active Teacher that
     * has not been explicitly overridden. Failures are reported per Teacher and never
     * silently rewrite a rate a snapshot already consumed.
     */
    public function saveGlobalTeacherRate(array $input): array {
        FinanceSupport::requireCapability(self::MANAGE_TEACHER_RATE_CAPABILITY);
        $amountMinor = PricingMoney::toMinor((string) ($input['amount'] ?? ''), self::TEACHER_CURRENCY);
        if ($amountMinor < 1) throw new \InvalidArgumentException('teacher_global_rate_required');
        $effectiveFrom = trim((string) ($input['effective_from'] ?? ''));
        if ($effectiveFrom === '') $effectiveFrom = gmdate('Y-m-d H:i:s');
        if (!FinanceRule::utc($effectiveFrom)) throw new \InvalidArgumentException('invalid_effective_from');
        $currentGlobal = $this->globalTeacherRate();
        if ($currentGlobal !== null) {
            $currentEffective = (string) ($currentGlobal['effective_from'] ?? '');
            if ($currentEffective !== '' && $effectiveFrom < $currentEffective) throw new \InvalidArgumentException('invalid_effective_from');
            if ($currentEffective === $effectiveFrom && (int) $currentGlobal['amount_minor'] !== $amountMinor) throw new \InvalidArgumentException('invalid_effective_from');
        }
        $apply = (string) ($input['apply_to_teachers'] ?? '1') === '1';
        // Store the new default first so every inherited row can name the exact settings version
        // it came from. If a per-Teacher write fails the setting remains saved and the error list
        // tells the administrator which Teacher needs review.
        $stored = $this->store(self::TEACHER_GLOBAL_RATE_KEY, 'teacher_rate', array(
            'amount_minor' => $amountMinor, 'currency' => self::TEACHER_CURRENCY,
            'effective_from' => $effectiveFrom, 'applied_teachers' => 0, 'errors' => array(),
        ));
        $settingVersion = (int) $stored['setting_version'];
        $applied = 0;
        $errors = array();
        if ($apply) {
            $overrides = $this->overrides();
            foreach ($this->activeTeachers() as $teacher) {
                $teacherId = (int) $teacher->id;
                if (in_array($teacherId, $overrides, true)) continue;
                $activation = $this->activationInstant($teacherId);
                if ($activation === null) continue; // Not yet eligible for compensation.
                $teacherEffectiveFrom = $this->later($effectiveFrom, $activation);
                if ($this->inheritedCurrent($teacherId, $amountMinor, $teacherEffectiveFrom)) continue;
                $live = $this->liveTeacherRate($teacherId);
                if ($live !== null && (string) ($live->rate_origin ?? '') !== 'global_inherited') {
                    $this->markOverride($teacherId, 'existing_rate_preserved');
                    continue;
                }
                try {
                    $this->rates->record($teacherId, array(
                        'scope_kind' => 'teacher', 'course_scope_id' => 0,
                        'amount_minor' => $amountMinor, 'currency' => self::TEACHER_CURRENCY,
                        'effective_from' => $teacherEffectiveFrom, 'compensation_basis' => 'per_session',
                        'rate_origin' => 'global_inherited', 'origin_setting_version' => $settingVersion,
                        'evidence_channel' => 'staff_record',
                        'evidence_reference' => 'finance-settings:global-teacher-rate:' . $teacherEffectiveFrom,
                        'evidence_at' => gmdate('Y-m-d H:i:s'),
                    ), 'finance-settings-global-rate-' . $teacherId . '-' . $teacherEffectiveFrom . '-' . $amountMinor);
                    $applied++;
                } catch (\Throwable $error) {
                    $errors[] = array('teacher_id' => $teacherId, 'reason' => $this->safeReason($error));
                }
            }
        }
        if ($applied !== 0 || $errors !== array()) {
            $stored = $this->store(self::TEACHER_GLOBAL_RATE_KEY, 'teacher_rate', array(
                'amount_minor' => $amountMinor, 'currency' => self::TEACHER_CURRENCY,
                'effective_from' => $effectiveFrom, 'applied_teachers' => $applied, 'errors' => $errors,
            ));
        }
        return $stored + array('applied_teachers' => $applied, 'errors' => $errors);
    }

    /** Record one explicit teacher or teacher/course rate in Toman; a teacher-scope rate marks the Teacher overridden. */
    public function saveTeacherRate(int $teacherId, array $input): array {
        FinanceSupport::requireCapability(self::MANAGE_TEACHER_RATE_CAPABILITY);
        if ($teacherId < 1) throw new \InvalidArgumentException('teacher_required');
        $amountMinor = PricingMoney::toMinor((string) ($input['amount'] ?? ''), self::TEACHER_CURRENCY);
        if ($amountMinor < 1) throw new \InvalidArgumentException('teacher_rate_required');
        $scope = (string) ($input['scope_kind'] ?? 'teacher');
        if (!in_array($scope, array('teacher', 'teacher_course'), true)) throw new \InvalidArgumentException('invalid_rate_scope');
        $courseId = $scope === 'teacher_course' ? max(0, (int) ($input['course_scope_id'] ?? 0)) : 0;
        $effectiveFrom = trim((string) ($input['effective_from'] ?? ''));
        if ($effectiveFrom === '') $effectiveFrom = gmdate('Y-m-d H:i:s');
        $rawKey = 'finance-settings-teacher-rate-' . $teacherId . '-' . $scope . '-' . $courseId . '-' . $effectiveFrom . '-' . $amountMinor;
        $result = $this->rates->record($teacherId, array(
            'scope_kind' => $scope, 'course_scope_id' => $courseId,
            'amount_minor' => $amountMinor, 'currency' => self::TEACHER_CURRENCY,
            'effective_from' => $effectiveFrom, 'compensation_basis' => 'per_session',
            'rate_origin' => 'explicit',
            'evidence_channel' => 'staff_record',
            'evidence_reference' => (string) ($input['evidence_reference'] ?? ('finance-settings:teacher-rate:' . $teacherId)),
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), $rawKey);
        if ($scope === 'teacher') $this->markOverride($teacherId, 'explicit_teacher_rate');
        return $result;
    }

    /**
     * ORP-FIN-016: record one effective-dated Student+Teacher (+Course) remuneration agreement.
     *
     * The UI amount is entered in Toman and converted to exact minor units; the scope always names
     * one Student and one Teacher (optionally one Course). A teacher-wide exclusion is never built.
     */
    public function saveRemunerationAgreement(int $studentId, int $teacherId, array $input, string $rawKey): array {
        FinanceSupport::requireCapability(self::MANAGE_TEACHER_RATE_CAPABILITY);
        if ($studentId < 1 || $teacherId < 1) throw new \InvalidArgumentException('remuneration_agreement_scope_required');
        $scope = (string) ($input['scope_kind'] ?? 'student_teacher');
        $courseId = $scope === 'student_teacher_course' ? max(0, (int) ($input['course_scope_id'] ?? 0)) : 0;
        $baseText = trim((string) ($input['base_rate_amount'] ?? ''));
        $baseMinor = null;
        if ($baseText !== '') {
            try { $baseMinor = PricingMoney::toMinor($baseText, self::TEACHER_CURRENCY); }
            catch (\InvalidArgumentException) { throw new \InvalidArgumentException('finance_amount_not_exact'); }
            if ($baseMinor < 1) throw new \InvalidArgumentException('finance_amount_not_exact');
        }
        $treatment = (string) ($input['golden_hour_treatment'] ?? 'inherit');
        $points = null;
        if ($treatment === 'override') {
            $percentage = trim((string) ($input['golden_hour_percentage'] ?? ''));
            if ($percentage === '') throw new \InvalidArgumentException('golden_hour_percentage_invalid');
            $points = GoldenHourRule::percentageToBasisPoints($percentage);
        }
        $effectiveFrom = trim((string) ($input['effective_from'] ?? ''));
        if ($effectiveFrom === '') $effectiveFrom = gmdate('Y-m-d H:i:s');
        $evidence = trim((string) ($input['evidence_reference'] ?? ''));
        if ($evidence === '') throw new \InvalidArgumentException('agreement_evidence_required');
        return $this->agreements->record($studentId, $teacherId, array(
            'scope_kind' => $scope, 'course_scope_id' => $courseId,
            'base_rate_amount_minor' => $baseMinor,
            'base_rate_currency' => $baseMinor === null ? null : self::TEACHER_CURRENCY,
            'golden_hour_treatment' => $treatment, 'golden_hour_basis_points' => $points,
            'effective_from' => $effectiveFrom,
            'evidence_channel' => 'staff_record', 'evidence_at' => gmdate('Y-m-d H:i:s'),
            'evidence_reference' => $evidence,
        ), $rawKey);
    }

    public function closeRemunerationAgreement(int $agreementId, string $effectiveUntil, array $input, string $rawKey): array {
        FinanceSupport::requireCapability(self::MANAGE_TEACHER_RATE_CAPABILITY);
        $input['evidence_channel'] = (string) ($input['evidence_channel'] ?? 'staff_record');
        $input['evidence_at'] = (string) ($input['evidence_at'] ?? gmdate('Y-m-d H:i:s'));
        if (trim((string) ($input['evidence_reference'] ?? '')) === '') $input['evidence_reference'] = 'finance-settings:remuneration-agreement-close:' . $agreementId . ':' . $effectiveUntil;
        return $this->agreements->close($agreementId, $effectiveUntil, $input, $rawKey);
    }

    public function withdrawRemunerationAgreement(int $agreementId, array $input, string $rawKey): array {
        FinanceSupport::requireCapability(self::MANAGE_TEACHER_RATE_CAPABILITY);
        $input['evidence_channel'] = (string) ($input['evidence_channel'] ?? 'staff_record');
        $input['evidence_at'] = (string) ($input['evidence_at'] ?? gmdate('Y-m-d H:i:s'));
        if (trim((string) ($input['evidence_reference'] ?? '')) === '') $input['evidence_reference'] = 'finance-settings:remuneration-agreement-withdraw:' . $agreementId . ':' . gmdate('Y-m-d H:i:s');
        if (!isset($input['reason_code']) || trim((string) $input['reason_code']) === '') $input['reason_code'] = 'operator_decision';
        return $this->agreements->withdraw($agreementId, $input, $rawKey);
    }

    /** Clear an override marker and reapply the current global default (effective now). */
    public function resumeGlobalTeacherRate(int $teacherId): array {
        FinanceSupport::requireCapability(self::MANAGE_TEACHER_RATE_CAPABILITY);
        $global = $this->globalTeacherRate();
        if (!$global || (int) $global['amount_minor'] < 1) throw new \InvalidArgumentException('teacher_global_rate_required');
        $resumeAt = $this->later(gmdate('Y-m-d H:i:s'), (string) ($global['effective_from'] ?? ''));
        $result = $this->rates->record($teacherId, array(
            'scope_kind' => 'teacher', 'course_scope_id' => 0,
            'amount_minor' => (int) $global['amount_minor'], 'currency' => self::TEACHER_CURRENCY,
            'effective_from' => $resumeAt, 'compensation_basis' => 'per_session',
            'rate_origin' => 'global_inherited', 'origin_setting_version' => (int) ($global['setting_version'] ?? 0) ?: null,
            'evidence_channel' => 'staff_record',
            'evidence_reference' => 'finance-settings:resume-global-rate:' . $teacherId,
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'finance-settings-resume-global-' . $teacherId . '-' . $resumeAt . '-' . (int) $global['amount_minor']);
        $overrides = array_values(array_filter($this->overrides(), static fn(int $id): bool => $id !== $teacherId));
        $this->store(self::TEACHER_OVERRIDES_KEY, 'teacher_ids', $overrides);
        return $result;
    }

    public function overrides(): array {
        $row = $this->repository->active(self::TEACHER_OVERRIDES_KEY);
        if (!$row) return array();
        $decoded = json_decode((string) $row->setting_value, true);
        if (!is_array($decoded)) return array();
        return array_values(array_unique(array_map('intval', array_filter($decoded, 'is_numeric'))));
    }

    /**
     * Mark one Teacher as explicitly overridden.
     *
     * Operator-initiated, so it requires the teacher-rate authority; the reason is a controlled
     * member of {@see OVERRIDE_REASONS}, the actor is the authenticated operator and the appended
     * override set records its own audit event. No earlier setting version is rewritten.
     */
    public function markOverride(int $teacherId, string $reason): void {
        FinanceSupport::requireCapability(self::MANAGE_TEACHER_RATE_CAPABILITY);
        $this->recordOverride($teacherId, $reason);
    }

    /**
     * The durable consequence of canonical Teacher activation: an already recorded explicit or
     * unclassified rate must survive a later global default.
     *
     * This is not an operator rate edit, so it carries no rate authority — activation can be driven
     * by the Teacher's own progress refresh. It is still guarded: an authenticated actor is required,
     * the preserved rate is re-proved from the recorded teacher-rate facts, the reason is fixed here
     * rather than supplied by the caller, and the append is audited.
     */
    public function recordActivationOverride(int $teacherId): void {
        FinanceSupport::actor();
        $live = $this->liveTeacherRate($teacherId);
        if ($live === null || (string) ($live->rate_origin ?? '') === 'global_inherited') throw new \RuntimeException('teacher_rate_override_evidence_missing');
        $this->recordOverride($teacherId, 'existing_rate_preserved');
    }

    private function recordOverride(int $teacherId, string $reason): void {
        if ($teacherId < 1) throw new \InvalidArgumentException('teacher_required');
        if (!in_array($reason, self::OVERRIDE_REASONS, true)) throw new \InvalidArgumentException('teacher_rate_override_reason_invalid');
        $overrides = $this->overrides();
        if (in_array($teacherId, $overrides, true)) return;
        $overrides[] = $teacherId;
        sort($overrides, SORT_NUMERIC);
        $this->store(self::TEACHER_OVERRIDES_KEY, 'teacher_ids', array_values($overrides), 'reason=' . $reason . ';teacher=' . $teacherId);
    }

    public function teacherHistory(int $teacherId): array {
        return (new Read\TeacherRateReadService())->timeline($teacherId);
    }

    private function inheritedCurrent(int $teacherId, int $amountMinor, string $effectiveFrom): bool {
        $row = $this->liveTeacherRate($teacherId);
        return $row !== null
            && (string) ($row->rate_origin ?? '') === 'global_inherited'
            && (int) $row->amount_minor === $amountMinor
            && (string) $row->currency === self::TEACHER_CURRENCY
            && (string) $row->effective_from === $effectiveFrom;
    }

    private function liveTeacherRate(int $teacherId): ?object {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT amount_minor,currency,effective_from,rate_origin,origin_setting_version FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND scope_kind='teacher' AND status='active' AND effective_until IS NULL ORDER BY id DESC",
            $teacherId
        )) ?: array();
        return count($rows) === 1 ? $rows[0] : null;
    }

    /** The recorded activation instant, or null when onboarding has not activated the Teacher. */
    private function activationInstant(int $teacherId): ?string {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $state = $wpdb->get_row($wpdb->prepare("SELECT state,activated_at FROM {$p}teacher_onboarding_states WHERE teacher_id=%d", $teacherId));
        if ($state === null) return gmdate('Y-m-d H:i:s'); // Legacy active Teacher without an onboarding row.
        if ((string) $state->state !== 'active') return null;
        return is_string($state->activated_at) && FinanceRule::utc($state->activated_at) ? $state->activated_at : gmdate('Y-m-d H:i:s');
    }

    private function later(string $left, string $right): string {
        return $left >= $right ? $left : $right;
    }

    /** @return list<object> */
    private function activeTeachers(): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return $wpdb->get_results("SELECT id FROM {$p}teachers WHERE status='active' AND archived_at IS NULL ORDER BY id") ?: array();
    }

    /** Append one immutable configuration version (never an in-place update) and its evidence. */
    private function store(string $key, string $type, mixed $value, ?string $reason = null): array {
        $actor = FinanceSupport::actor();
        $now = gmdate('Y-m-d H:i:s');
        $this->repository->begin();
        try {
            $existing = $this->repository->active($key, true);
            if ($existing) $this->repository->supersede((int) $existing->id, $now, $actor);
            $version = $this->repository->nextVersion($key);
            $id = $this->repository->insert(array(
                'uid' => Identifier::uid(), 'setting_key' => $key, 'setting_type' => $type,
                'setting_value' => wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'setting_version' => $version,
                'status' => 'active', 'active_slot' => 1, 'created_at' => $now, 'created_by' => $actor,
                'updated_at' => $now, 'updated_by' => $actor,
            ));
            $detail = $key . ($reason === null ? '' : ';' . $reason);
            $this->repository->audit($id, $key, 'record', $actor, $now, $detail);
            $this->repository->commit();
            return array('setting_id' => $id, 'setting_version' => $version, 'saved' => true);
        } catch (\Throwable $error) {
            $this->repository->rollback();
            throw $error;
        }
    }

    private function safeReason(\Throwable $error): string {
        $message = trim($error->getMessage());
        if (preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1) return $message;
        return 'teacher_rate_write_failed';
    }
}
