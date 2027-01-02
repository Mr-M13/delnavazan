<?php
/**
 * Pure ORP-FIN-016 / ORP-REM-058 remuneration-agreement validation and golden-hour treatment tests.
 *
 * No WordPress, database, provider, network or clock-dependent fixture is used.
 */
$root = dirname(__DIR__);
require_once $root . '/src/Core/Application/Finance/FinanceRule.php';
require_once $root . '/src/Core/Application/Finance/Integrity/FinanceRemunerationAgreementIntegrity.php';
require_once $root . '/src/Core/Application/Finance/Pricing/PricingMoney.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourRule.php';
require_once $root . '/src/Core/Application/Finance/FinanceRefusalException.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowDefinition.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowResolver.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourCalculator.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourPayService.php';

use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourPayService;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourRule;
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceRemunerationAgreementIntegrity;

$failures = array();
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) $failures[] = $message;
};
$row = static function (array $overrides = array()): object {
    return (object) array_merge(array(
        'id' => 1, 'student_id' => 42, 'teacher_id' => 17,
        'scope_kind' => 'student_teacher', 'course_scope_id' => 0,
        'base_rate_amount_minor' => 500000, 'base_rate_currency' => 'TOM',
        'golden_hour_treatment' => 'suppress', 'golden_hour_basis_points' => null,
        'effective_from' => '2026-10-01 00:00:00', 'effective_until' => null,
        'status' => 'active', 'agreement_version' => 1, 'active_slot' => 1,
    ), $overrides);
};
$refusal = static function (callable $call): ?string {
    try { $call(); } catch (Throwable $error) { return $error->getMessage(); }
    return null;
};

// Scope vocabulary is Student-scoped only; a teacher-wide exclusion is never admitted.
$check(FinanceRule::remunerationScopeValid('student_teacher', 0), 'A Student+Teacher scope must be valid.');
$check(FinanceRule::remunerationScopeValid('student_teacher_course', 12), 'A Student+Teacher+Course scope must be valid.');
$check(!FinanceRule::remunerationScopeValid('student_teacher', 12), 'A Student+Teacher scope must not carry a Course id.');
$check(!FinanceRule::remunerationScopeValid('student_teacher_course', 0), 'A Student+Teacher+Course scope needs a real Course.');
$check(!FinanceRule::remunerationScopeValid('teacher', 0), 'A teacher-wide scope is never a remuneration agreement.');
$check(FinanceRule::member('suppress', FinanceRule::GOLDEN_HOUR_TREATMENTS) && FinanceRule::member('override', FinanceRule::GOLDEN_HOUR_TREATMENTS), 'Suppress and override treatments must be declared.');

FinanceRemunerationAgreementIntegrity::validate($row());
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('student_id' => 0)))) === 'finance_parent_not_live', 'A Student is required.');
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('scope_kind' => 'teacher', 'course_scope_id' => 0)))) === 'rate_scope_violation', 'A teacher-wide row must be refused.');
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('base_rate_amount_minor' => null)))) === 'finance_amount_not_exact', 'A base amount requires its currency.');
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('base_rate_amount_minor' => 0)))) === 'finance_amount_not_exact', 'An agreed base rate must be positive.');
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('golden_hour_treatment' => 'override', 'golden_hour_basis_points' => null)))) === 'finance_vocabulary_member_not_allowed', 'Override treatment requires exact basis points.');
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('golden_hour_treatment' => 'suppress', 'golden_hour_basis_points' => 2000)))) === 'finance_vocabulary_member_not_allowed', 'Suppress treatment records no override points.');
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('golden_hour_treatment' => 'override', 'golden_hour_basis_points' => 12000)))) === 'finance_vocabulary_member_not_allowed', 'Override points must stay within 0..10000.');
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('effective_until' => '2026-09-01 00:00:00')))) === 'teacher_rate_timeline_overlap', 'An interval cannot end before it starts.');
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('active_slot' => null, 'status' => 'withdrawn', 'effective_until' => null)))) === 'teacher_rate_state_not_resolvable', 'A withdrawn agreement must carry a closed interval.');
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::validate($row(array('status' => 'superseded')))) === 'teacher_rate_state_not_resolvable', 'A non-active row cannot keep the live slot.');

$first = $row(array('status' => 'superseded', 'active_slot' => null, 'effective_until' => '2026-11-01 00:00:00'));
$second = $row(array('id' => 2, 'effective_from' => '2026-11-01 00:00:00', 'agreement_version' => 2));
FinanceRemunerationAgreementIntegrity::timeline(array($first, $second));
$overlap = $row(array('id' => 2, 'effective_from' => '2026-10-15 00:00:00', 'agreement_version' => 2));
$check($refusal(fn() => FinanceRemunerationAgreementIntegrity::timeline(array($first, $overlap))) === 'teacher_rate_timeline_overlap', 'Two intervals of one scope may not overlap.');
$check(FinanceRemunerationAgreementIntegrity::covers($first, '2026-10-31 23:59:59') && !FinanceRemunerationAgreementIntegrity::covers($first, '2026-11-01 00:00:00'), 'Agreement intervals are half-open.');
$empty = $row(array('status' => 'withdrawn', 'active_slot' => null, 'effective_until' => '2026-10-01 00:00:00'));
FinanceRemunerationAgreementIntegrity::validate($empty);
$check(!FinanceRemunerationAgreementIntegrity::covers($empty, '2026-10-01 00:00:00'), 'A withdrawn future agreement covers no instant.');
$futureClosed = $row(array('status' => 'withdrawn', 'active_slot' => null, 'effective_until' => '2026-12-01 00:00:00'));
FinanceRemunerationAgreementIntegrity::validate($futureClosed);
$check(FinanceRemunerationAgreementIntegrity::covers($futureClosed, '2026-10-20 00:00:00', '2026-11-15 00:00:00'), 'A withdrawn agreement still covers historical instants before the withdrawal instant.');
$check(!FinanceRemunerationAgreementIntegrity::covers($futureClosed, '2026-11-20 00:00:00', '2026-11-15 00:00:00'), 'A withdrawn future-closed agreement must not cover instants after withdrawal.');
$check(!FinanceRemunerationAgreementIntegrity::covers($futureClosed, '2026-11-15 00:00:00', '2026-11-15 00:00:00'), 'Withdrawal coverage is half-open at the withdrawal instant.');

// Golden-hour recorded corrections honour the recorded agreement treatment and never resurrect a
// suppressed bonus or lose an overridden percentage.
$window = array('source' => 'GLOBAL_IRAN', 'timezone' => 'Asia/Tehran', 'weekdays' => array(1,2,3,4,5,6,7), 'start' => '16:00', 'end' => '21:00', 'bonus_basis_points' => 2000);
$recorded = static fn(array $overrides = array()): array => array_merge(array(
    'policy_setting_version' => 3, 'global_policy_setting_version' => 3,
    'policy_timezone' => 'Asia/Tehran', 'lesson_starts_at_utc' => '2026-10-05 12:30:00', 'lesson_ends_at_utc' => '2026-10-05 13:30:00',
    'eligible_seconds' => 3600, 'window_definitions' => array($window), 'calculation_outcome' => GoldenHourRule::OUTCOME_APPLIED,
), $overrides);
$legacy = GoldenHourPayService::recordedCalculation($recorded(), 4000);
$check($legacy['bonus_minor'] === 800 && $legacy['total_minor'] === 4800, 'Legacy recorded details must keep their policy bonus.');
$suppressed = GoldenHourPayService::recordedCalculation($recorded(array('agreement_golden_hour_treatment' => 'suppress')), 4000);
$check($suppressed['bonus_minor'] === 0 && $suppressed['total_minor'] === 4000 && $suppressed['outcome'] === GoldenHourRule::OUTCOME_AGREEMENT_SUPPRESSED, 'A suppressed agreement correction must never resurrect the bonus.');
$overridden = GoldenHourPayService::recordedCalculation($recorded(array('agreement_golden_hour_treatment' => 'override', 'agreement_golden_hour_basis_points' => 3000)), 4000);
$check($overridden['bonus_minor'] === 1200 && $overridden['total_minor'] === 5200 && $overridden['outcome'] === GoldenHourRule::OUTCOME_APPLIED, 'An overridden agreement correction must use its recorded percentage.');
$zeroOverride = GoldenHourPayService::recordedCalculation($recorded(array('agreement_golden_hour_treatment' => 'override', 'agreement_golden_hour_basis_points' => 0)), 4000);
$check($zeroOverride['bonus_minor'] === 0 && $zeroOverride['total_minor'] === 4000 && $zeroOverride['outcome'] === GoldenHourRule::OUTCOME_AGREEMENT_SUPPRESSED, 'A 0% override must pay zero bonus.');
$correctedBase = GoldenHourPayService::recordedCalculation($recorded(array('agreement_golden_hour_treatment' => 'override', 'agreement_golden_hour_basis_points' => 3000)), 8000);
$check($correctedBase['bonus_minor'] === 2400 && $correctedBase['total_minor'] === 10400, 'A corrected agreed base with an override must recalculate proportionally.');

if ($failures !== array()) {
    fwrite(STDERR, "Remuneration agreement unit failures:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "PASS remuneration-agreement-unit\n";
