<?php
/**
 * Pure Golden-hour teacher pay calculation and policy tests.
 *
 * No WordPress, database, provider, network or clock-dependent fixture is used.
 */
$root = dirname(__DIR__);
require_once $root . '/src/Core/Application/AcademyDemandWindowRule.php';
require_once $root . '/src/Core/Application/Finance/Pricing/PricingMoney.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourRule.php';
require_once $root . '/src/Core/Application/Finance/FinanceRefusalException.php';
require_once $root . '/src/Core/Application/Finance/LessonFinanceCaptureContext.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowDefinition.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowResolver.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourCalculator.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourAreaResolver.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourTeacherWindowProjection.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourPayService.php';

use Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourAreaResolver;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourCalculator;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourPayService;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourRule;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourWindowDefinition;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourTeacherWindowProjection;
use Delnavazan\Platform\Core\Application\Finance\LessonFinanceCaptureContext;

$failures = array();
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) $failures[] = $message;
};
$window = static function (string $start, string $end, int $basisPoints, array $days = array(1,2,3,4,5,6,7)): array {
    return array('weekdays'=>$days,'start'=>$start,'end'=>$end,'bonus_basis_points'=>$basisPoints);
};

// Disabled and 0% policies increase no liability.
$zero = GoldenHourCalculator::calculate(4000, '2026-10-05 06:00:00', '2026-10-05 07:00:00', array(), 'Australia/Brisbane');
$check($zero['bonus_minor'] === 0 && $zero['total_minor'] === 4000, 'A disabled policy must leave base pay unchanged.');
$zeroPercent = GoldenHourCalculator::calculate(4000, '2026-10-05 06:00:00', '2026-10-05 07:00:00', array($window('16:00','21:00',0)), 'Australia/Brisbane');
$check($zeroPercent['bonus_minor'] === 0 && $zeroPercent['total_minor'] === 4000, 'A 0% policy must leave base pay unchanged.');

// Full overlap: 06:00–07:00 UTC is 16:00–17:00 in Australia/Brisbane.
$full = GoldenHourCalculator::calculate(4000, '2026-10-05 06:00:00', '2026-10-05 07:00:00', array($window('16:00','21:00',2000)), 'Australia/Brisbane');
$check($full['eligible_minutes'] === 60 && $full['bonus_minor'] === 800 && $full['total_minor'] === 4800, 'Full overlap must earn base 40.00 + bonus 8.00.');

// Partial overlap: local 15:30–16:30 means only 30 of 60 minutes are inside.
$partial = GoldenHourCalculator::calculate(4000, '2026-10-05 05:30:00', '2026-10-05 06:30:00', array($window('16:00','21:00',2000)), 'Australia/Brisbane');
$check($partial['eligible_minutes'] === 30 && $partial['bonus_minor'] === 400 && $partial['total_minor'] === 4400, 'Partial overlap must apply 20% to half the payable session.');

// Zero overlap and exact half-open boundaries.
$before = GoldenHourCalculator::calculate(4000, '2026-10-05 04:00:00', '2026-10-05 05:00:00', array($window('16:00','21:00',2000)), 'Australia/Brisbane');
$atStart = GoldenHourCalculator::calculate(4000, '2026-10-05 06:00:00', '2026-10-05 07:00:00', array($window('16:00','21:00',2000)), 'Australia/Brisbane');
$atEnd = GoldenHourCalculator::calculate(4000, '2026-10-05 11:00:00', '2026-10-05 12:00:00', array($window('16:00','21:00',2000)), 'Australia/Brisbane');
$check($before['bonus_minor'] === 0, 'No overlap must pay zero bonus.');
$check($atStart['bonus_minor'] === 800, 'A lesson starting exactly at the window start is eligible.');
$check($atEnd['bonus_minor'] === 0, 'A lesson starting exactly at the window end is not eligible for that window.');

// The area timezone, not the Teacher/browser timezone, determines the result.
$au = GoldenHourCalculator::calculate(4000, '2026-10-05 06:00:00', '2026-10-05 07:00:00', array($window('16:00','21:00',2000)), 'Australia/Brisbane');
$gb = GoldenHourCalculator::calculate(4000, '2026-10-05 06:00:00', '2026-10-05 07:00:00', array($window('16:00','21:00',2000)), 'Europe/London');
$check($au['bonus_minor'] === 800 && $gb['bonus_minor'] === 0, 'The same UTC lesson must differ by configured service-area timezone.');

// Daylight-saving transitions: local 16:00–21:00 moves in UTC but remains the same local window.
$dstSummer = GoldenHourCalculator::calculate(4000, '2026-10-24 15:00:00', '2026-10-24 20:00:00', array($window('16:00','21:00',2000)), 'Europe/London');
$dstWinter = GoldenHourCalculator::calculate(4000, '2026-10-25 16:00:00', '2026-10-25 21:00:00', array($window('16:00','21:00',2000)), 'Europe/London');
$dstSpring = GoldenHourCalculator::calculate(4000, '2026-03-29 15:00:00', '2026-03-29 20:00:00', array($window('16:00','21:00',2000)), 'Europe/London');
$check($dstSummer['bonus_minor'] === 800 && $dstWinter['bonus_minor'] === 800 && $dstSpring['bonus_minor'] === 800, 'A local window must survive both daylight-saving transitions.');

// Spring-forward gap: the local 01:00–02:00 window does not exist on 29 March 2026 in London, so
// it must pay nothing instead of being stretched into an invented day-long window.
$springPolicy = array(
    'enabled' => true, 'timezone' => 'Europe/London', 'weekdays' => array(7),
    'start' => '01:00', 'end' => '02:00',
    'periods' => array(array('start' => '01:00', 'end' => '02:00')),
    'bonus_basis_points' => 2000, 'rules_configured' => true, 'configured' => true,
    'rules' => array(array('weekdays' => array(7), 'start' => '01:00', 'end' => '02:00', 'bonus_basis_points' => 2000)),
);
$gapLesson = GoldenHourCalculator::calculate(4000, '2026-03-29 00:00:00', '2026-03-29 03:00:00', array($window('01:00','02:00',2000,array(7))), 'Europe/London');
$check($gapLesson['eligible_minutes'] === 0 && $gapLesson['bonus_minor'] === 0, 'A window that does not exist on a spring-forward day must pay zero.');
$check($gapLesson['total_seconds'] === 10800, 'The payable lesson duration must stay untouched by a nonexistent window.');
$gapPartial = GoldenHourCalculator::calculate(4000, '2026-03-29 00:00:00', '2026-03-29 03:00:00', array($window('00:30','01:30',2000,array(7))), 'Europe/London');
$check($gapPartial['eligible_minutes'] === 30 && $gapPartial['bonus_minor'] === 133, 'A window crossing a spring-forward gap must pay only its existing half hour.');
$springProjection = GoldenHourTeacherWindowProjection::forPolicy($springPolicy, 'UTC', new \DateTimeImmutable('2026-03-29 00:00:00', new \DateTimeZone('UTC')), 1, true);
$check($springProjection['days'][0]['has_window'] === false && $springProjection['days'][0]['intervals'] === array(), 'The Teacher projection must not present a spring-forward window that cannot pay.');
$check($gapLesson['eligible_minutes'] === $springProjection['days'][0]['total_minutes'], 'The calculator and the Teacher projection must agree that a nonexistent window pays nothing.');

// Fall-back fold: 25 October 2026 in London repeats 01:00–02:00. The documented rule anchors a
// repeated wall time on its later (post-transition) occurrence, exactly once, in every caller.
$foldWindow = array($window('01:00','02:00',2000,array(7)));
$foldFirst = GoldenHourCalculator::calculate(4000, '2026-10-25 00:00:00', '2026-10-25 02:00:00', $foldWindow, 'Europe/London');
$foldSecond = GoldenHourCalculator::calculate(4000, '2026-10-25 00:00:00', '2026-10-25 02:00:00', $foldWindow, 'Europe/London');
$check($foldFirst === $foldSecond, 'The repeated fall-back hour must resolve deterministically.');
$check($foldFirst['eligible_minutes'] === 60, 'A window inside the repeated hour must be anchored on exactly one occurrence, not two.');
$foldSpan = GoldenHourCalculator::calculate(4000, '2026-10-24 23:00:00', '2026-10-25 04:00:00', array($window('00:30','03:00',2000,array(7))), 'Europe/London');
$check($foldSpan['eligible_minutes'] === 210, 'A window spanning the fold must keep its real elapsed duration, unchanged from the intended local window.');
$foldPolicy = $springPolicy;
$foldPolicy['start'] = '01:00';
$foldPolicy['end'] = '02:00';
$foldProjection = GoldenHourTeacherWindowProjection::forPolicy($foldPolicy, 'UTC', new \DateTimeImmutable('2026-10-25 00:00:00', new \DateTimeZone('UTC')), 1, true);
$check($foldProjection['days'][0]['total_minutes'] === $foldFirst['eligible_minutes'], 'The calculator and the Teacher projection must agree on the repeated fall-back hour.');

// The shared window validation must not change either daylight-saving rule.
$validatedGap = GoldenHourCalculator::calculate(4000, '2026-03-29 00:00:00', '2026-03-29 03:00:00', array($window('01:00','02:00',2000,array(7))), 'Europe/London', 'policy version 3');
$check($validatedGap['eligible_minutes'] === 0 && $validatedGap['bonus_minor'] === 0 && $validatedGap['eligible_seconds'] === $gapLesson['eligible_seconds'], 'Validating the window shape must not change the spring-forward gap rule.');
$validatedFold = GoldenHourCalculator::calculate(4000, '2026-10-25 00:00:00', '2026-10-25 02:00:00', array($window('01:00','02:00',2000,array(7))), 'Europe/London', 'policy version 3');
$check($validatedFold === $foldFirst, 'Validating the window shape must not change the repeated fall-back hour.');

// Additional global Iran window: each window keeps its own timezone.
$multi = GoldenHourCalculator::calculate(4000, '2026-10-05 12:30:00', '2026-10-05 13:30:00', array(
    array('source'=>'GLOBAL_IRAN','timezone'=>'Asia/Tehran','weekdays'=>array(1,2,3,4,5,6,7),'start'=>'16:00','end'=>'21:00','bonus_basis_points'=>3000),
), 'Asia/Tehran');
$check($multi['eligible_minutes'] === 60 && $multi['bonus_minor'] === 1200 && $multi['total_minor'] === 5200, 'The global Iran window must calculate from Asia/Tehran regardless of the lesson/teacher location.');
$highest = GoldenHourCalculator::calculate(4000, '2026-10-05 16:00:00', '2026-10-05 17:00:00', array(
    array('source'=>'GB','timezone'=>'Europe/London','weekdays'=>array(1,2,3,4,5,6,7),'start'=>'16:00','end'=>'21:00','bonus_basis_points'=>2000),
    array('source'=>'GLOBAL_IRAN','timezone'=>'Asia/Tehran','weekdays'=>array(1,2,3,4,5,6,7),'start'=>'16:00','end'=>'21:00','bonus_basis_points'=>3000),
), 'Europe/London');
$check($highest['eligible_minutes'] === 60 && $highest['bonus_minor'] === 1200, 'An overlapping area and global window must apply the highest percentage once, not stack.');

// Overlapping windows do not stack: the highest percentage applies once to each minute.
$overlap = GoldenHourCalculator::calculate(4000, '2026-10-05 06:00:00', '2026-10-05 11:00:00', array($window('16:00','19:00',2000), $window('18:00','21:00',3000)), 'Australia/Brisbane');
$check($overlap['eligible_minutes'] === 300 && $overlap['bonus_minor'] === 1040 && $overlap['total_minor'] === 5040, 'Overlapping windows must apply the highest percentage once per minute (26% weighted, not 50%).');
$breakdownSum = array_sum(array_column($overlap['breakdown'], 'bonus_minor'));
$check($breakdownSum === $overlap['bonus_minor'], 'The applied window breakdown must sum exactly to the total bonus.');

// Exact integer rounding.
$check(GoldenHourRule::percentageAmount(4005, 2000) === 801, 'Currency rounding must be exact half-up.');
$check(GoldenHourRule::percentageAmount(4004, 2000) === 801, 'Currency rounding must be applied once.');
$check(GoldenHourRule::percentageAmount(4002, 2000) === 800, 'Currency rounding must not round up below half a minor unit.');

// Percentage validation is finite, non-negative and bounded by the documented 100% limit.
foreach (array('0', '15', '20.5', '100', '100.00') as $valid) {
    try { GoldenHourRule::percentageToBasisPoints($valid); } catch (Throwable $error) { $failures[] = 'Valid percentage rejected: ' . $valid; }
}
foreach (array('-1', '100.01', '101', '1e2', 'NaN', 'INF', '', '20.555') as $invalid) {
    try { GoldenHourRule::percentageToBasisPoints($invalid); $failures[] = 'Invalid percentage accepted: ' . $invalid; } catch (InvalidArgumentException $expected) {}
}

// Configuration validation rejects invalid values instead of silently changing them.
$globalDefaults = GoldenHourRule::globalDefinition();
$global = GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, array(
    'enabled' => '1', 'timezone' => 'Asia/Tehran', 'weekdays' => array(1,2,3,4,5,6,7),
    'periods' => array(array('start'=>'06:00','end'=>'10:00'), array('start'=>'22:00','end'=>'02:00')),
    'bonus_percentage' => '25', 'effective_from' => '2026-10-01 00:00:00', 'effective_until' => '',
), $globalDefaults);
$check($global['area'] === GoldenHourRule::GLOBAL_IRAN_KEY && $global['timezone'] === 'Asia/Tehran' && $global['bonus_basis_points'] === 2500, 'The global Iran policy must normalise with the fixed Asia/Tehran timezone.');
$check($global['periods'] === array(array('start'=>'06:00','end'=>'10:00'), array('start'=>'22:00','end'=>'02:00')), 'Multiple Iran periods, including an overnight period, must be preserved.');
$check(!$globalDefaults['enabled'] && $globalDefaults['bonus_basis_points'] === 0, 'The structural default must be disabled at 0%.');
foreach (array(
    array('periods' => array(array('start'=>'10:00','end'=>'10:00')), 'message' => 'zero-length period'),
    array('periods' => array(array('start'=>'25:00','end'=>'10:00')), 'message' => 'invalid start time'),
    array('periods' => array_fill(0, 13, array('start'=>'06:00','end'=>'10:00')), 'message' => 'too many periods'),
    array('weekdays' => array(), 'message' => 'empty weekdays'),
    array('bonus_percentage' => '-5', 'message' => 'negative percentage'),
    array('effective_from' => 'not-a-date', 'message' => 'invalid effective date'),
    array('effective_until' => '2026-09-01 00:00:00', 'message' => 'effective-until before effective-from'),
) as $probe) {
    $input = array('enabled' => '1','timezone' => 'Asia/Tehran','weekdays' => array(1,2,3,4,5),'periods' => array(array('start'=>'16:00','end'=>'21:00')),'bonus_percentage' => '20','effective_from' => '2026-10-01 00:00:00','effective_until' => '');
    $input = array_merge($input, $probe);
    unset($input['message']);
    try { GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, $input, $globalDefaults); $failures[] = 'Invalid policy accepted: ' . $probe['message']; } catch (InvalidArgumentException $expected) {}
}

// The policy timezone is stored state. A request-shaped `timezone` key is ignored, while the
// service-supplied stored zone is validated and accepted.
$postShaped = GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, array(
    'enabled' => '1', 'timezone' => 'Europe/London', 'weekdays' => array(1,2,3,4,5),
    'periods' => array(array('start'=>'16:00','end'=>'21:00')), 'bonus_percentage' => '20',
    'effective_from' => '2026-10-01 00:00:00', 'effective_until' => '',
), $globalDefaults);
$check($postShaped['timezone'] === 'Asia/Tehran', 'A submitted timezone must never change the stored policy zone.');
$postInvalid = GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, array(
    'enabled' => '1', 'timezone' => 'Not/AZone', 'weekdays' => array(1,2,3,4,5),
    'periods' => array(array('start'=>'16:00','end'=>'21:00')), 'bonus_percentage' => '20',
    'effective_from' => '2026-10-01 00:00:00', 'effective_until' => '',
), $globalDefaults);
$check($postInvalid['timezone'] === 'Asia/Tehran', 'An invalid submitted timezone must be ignored rather than invalidate the save.');
$stored = GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, array(
    'enabled' => '1', 'stored_timezone' => 'europe/london', 'weekdays' => array(1,2,3,4,5),
    'periods' => array(array('start'=>'16:00','end'=>'21:00')), 'bonus_percentage' => '20',
    'effective_from' => '2026-10-01 00:00:00', 'effective_until' => '',
), $globalDefaults);
$check($stored['timezone'] === 'Europe/London', 'A recorded policy zone must be validated and canonicalised, not replaced.');
foreach (array('Not/AZone', '', str_repeat('A', 65)) as $invalidZone) {
    $input = array('enabled' => '1', 'stored_timezone' => $invalidZone, 'weekdays' => array(1,2,3,4,5),
        'periods' => array(array('start'=>'16:00','end'=>'21:00')), 'bonus_percentage' => '20',
        'effective_from' => '2026-10-01 00:00:00', 'effective_until' => '');
    try { GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, $input, $globalDefaults); $failures[] = 'Invalid stored timezone accepted: ' . $invalidZone; } catch (InvalidArgumentException $expected) {}
}

// Overnight calculation: 22:00–02:00 Asia/Tehran crosses local midnight.
$overnight = GoldenHourCalculator::calculate(4000, '2026-10-05 19:00:00', '2026-10-05 20:00:00', array(
    array('source'=>'GLOBAL_IRAN','timezone'=>'Asia/Tehran','weekdays'=>array(1,2,3,4,5,6,7),'start'=>'22:00','end'=>'02:00','bonus_basis_points'=>2000),
), 'Asia/Tehran');
$check($overnight['eligible_minutes'] === 60 && $overnight['bonus_minor'] === 800, 'A late-night Iran period must cross midnight correctly.');

// Versioned effective dates choose the version covering the occurrence, not today's page view.
$v1 = array('enabled'=>true,'timezone'=>'Australia/Brisbane','weekdays'=>array(1,2,3,4,5),'start'=>'16:00','end'=>'21:00','bonus_basis_points'=>2000,'effective_from'=>'2026-01-01 00:00:00','effective_until'=>null,'setting_version'=>1);
$v2 = array('enabled'=>true,'timezone'=>'Australia/Brisbane','weekdays'=>array(1,2,3,4,5),'start'=>'16:00','end'=>'21:00','bonus_basis_points'=>0,'effective_from'=>'2026-06-01 00:00:00','effective_until'=>null,'setting_version'=>2);
$check((int) GoldenHourRule::resolveVersion(array($v1,$v2), '2026-05-10 00:00:00')['bonus_basis_points'] === 2000, 'An occurrence before the new effective date must use the prior version.');
$check((int) GoldenHourRule::resolveVersion(array($v1,$v2), '2026-06-01 00:00:00')['bonus_basis_points'] === 0, 'An occurrence on the new effective date must use the new version.');

// Append-only history: nothing is rewritten, so a version's end is derived from its successor.
$closed = GoldenHourRule::closeIntervals(array($v2,$v1));
$check($closed[0]['effective_until'] === '2026-06-01 00:00:00', 'The earlier version must be closed by the successor effective instant.');
$check($closed[1]['effective_until'] === null, 'The last version must stay open.');
$check($v1['effective_until'] === null && $v2['effective_until'] === null, 'Closing an interval must not mutate the recorded versions.');
$historical = GoldenHourRule::resolveVersion(array($v1,$v2), '2026-03-01 00:00:00');
$check((int) $historical['setting_version'] === 1 && $historical['effective_until'] === '2026-06-01 00:00:00', 'A historical instant must keep resolving its own version inside the derived interval.');
$explicitCap = array('effective_from'=>'2026-01-01 00:00:00','effective_until'=>'2026-04-01 00:00:00','setting_version'=>1,'bonus_basis_points'=>2000);
$capped = GoldenHourRule::closeIntervals(array($explicitCap, $v2));
$check($capped[0]['effective_until'] === '2026-04-01 00:00:00', 'A recorded end date must stay earlier than a later successor start.');
$check(GoldenHourRule::resolveVersion(array($explicitCap, $v2), '2026-04-01 00:00:00') === null, 'A closed interval must not cover its own end instant.');

// A same-window row may succeed a prior row at a later effective instant without a false overlap.
$succession = GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, array(
    'enabled' => '1', 'timezone' => GoldenHourRule::GLOBAL_IRAN_TIMEZONE, 'effective_from' => '2026-01-01 00:00:00',
    'rules' => array(
        array('weekdays' => array(1), 'start' => '16:00', 'end' => '21:00', 'bonus_percentage' => '20', 'effective_from' => '2026-01-01 00:00:00'),
        array('weekdays' => array(1), 'start' => '16:00', 'end' => '21:00', 'bonus_percentage' => '10', 'effective_from' => '2026-06-01 00:00:00'),
    ),
), $globalDefaults);
$check(count($succession['rules']) === 2, 'A same-window successor row must be accepted at a later effective instant.');
$beforeSuccession = GoldenHourRule::rulesAt($succession['rules'], '2026-03-01 00:00:00');
$afterSuccession = GoldenHourRule::rulesAt($succession['rules'], '2026-07-01 00:00:00');
$check(count($beforeSuccession) === 1 && (int) $beforeSuccession[0]['bonus_basis_points'] === 2000, 'The predecessor row must be the only row in force before the successor instant.');
$check(count($afterSuccession) === 1 && (int) $afterSuccession[0]['bonus_basis_points'] === 1000, 'The successor must close the predecessor, so a lowered bonus takes effect instead of the earlier max.');
$ambiguous = false;
try {
    GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, array(
        'enabled' => '1', 'timezone' => GoldenHourRule::GLOBAL_IRAN_TIMEZONE, 'effective_from' => '2026-01-01 00:00:00',
        'rules' => array(
            array('weekdays' => array(1), 'start' => '16:00', 'end' => '21:00', 'bonus_percentage' => '20', 'effective_from' => '2026-01-01 00:00:00'),
            array('weekdays' => array(1), 'start' => '16:00', 'end' => '21:00', 'bonus_percentage' => '10', 'effective_from' => '2026-01-01 00:00:00'),
        ),
    ), $globalDefaults);
} catch (Throwable $error) { $ambiguous = $error->getMessage() === 'golden_hour_period_overlap'; }
$check($ambiguous, 'Two rows for the identical window at the same instant must stay refused as ambiguous.');
$stillOverlapping = false;
try {
    GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, array(
        'enabled' => '1', 'timezone' => GoldenHourRule::GLOBAL_IRAN_TIMEZONE, 'effective_from' => '2026-01-01 00:00:00',
        'rules' => array(
            array('weekdays' => array(1), 'start' => '16:00', 'end' => '21:00', 'bonus_percentage' => '20', 'effective_from' => '2026-01-01 00:00:00'),
            array('weekdays' => array(1), 'start' => '18:00', 'end' => '21:00', 'bonus_percentage' => '10', 'effective_from' => '2026-06-01 00:00:00'),
        ),
    ), $globalDefaults);
} catch (Throwable $error) { $stillOverlapping = $error->getMessage() === 'golden_hour_period_overlap'; }
$check($stillOverlapping, 'A partially overlapping later row must stay refused; only an identical window can succeed.');

// The preview uses the actual configured currency, never a hard-coded pound sign.
$preview = GoldenHourRule::previewText(4000, 'AUD', 2000, 'Australia/Brisbane');
$check(str_contains($preview, 'A$40.00') && str_contains($preview, 'A$48.00') && str_contains($preview, 'A$8.00'), 'The preview must use the configured currency and actual amounts.');
$check(!str_contains($preview, '£'), 'The preview must not hard-code pounds.');

// A legacy period policy keeps its one recorded rate through the same effective-rule authority.
$legacySummary = GoldenHourRule::effectiveBonus($global, '2026-10-05 12:30:00');
$check($legacySummary['enabled'] === true && $legacySummary['rates'] === array(2500), 'A legacy period policy must keep its single recorded rate.');
$check(count($legacySummary['rules']) === 2, 'Every legacy period must stay in force for the pay resolver.');

// Regression: the policy-level rate is never taken from row 0. A 0% first row with a later
// paying row must enable the bonus, pay the later rate and show that same rate to the Teacher.
$mixedPolicy = GoldenHourRule::normalizePolicy(GoldenHourRule::GLOBAL_IRAN_KEY, array(
    'enabled' => '1', 'stored_timezone' => 'Asia/Tehran', 'effective_from' => '2026-01-01 00:00:00',
    'rules' => array(
        array('weekdays' => array(1,2,3,4,5,6,7), 'start' => '16:00', 'end' => '21:00', 'bonus_percentage' => '0', 'effective_from' => '2026-01-01 00:00:00'),
        array('weekdays' => array(1,2,3,4,5,6,7), 'start' => '22:00', 'end' => '23:00', 'bonus_percentage' => '30', 'effective_from' => '2026-01-01 00:00:00'),
    ),
), $globalDefaults);
$check(count($mixedPolicy['rules']) === 2, 'The mixed 0%/30% policy must normalise two rows.');
$check((int) $mixedPolicy['bonus_basis_points'] === 3000, 'The policy-level summary must be the effective maximum, never row 0.');
$mixedInstant = '2026-10-05 18:30:00'; // 22:00 Asia/Tehran on a Monday.
$mixedSummary = GoldenHourRule::effectiveBonus($mixedPolicy, $mixedInstant);
$check($mixedSummary['enabled'] === true, 'A 0% first row must not disable a later paying row.');
$check($mixedSummary['max'] === 3000 && $mixedSummary['mixed'] === false, 'Only the 30% row pays at this instant.');
$mixedWindows = array();
foreach ($mixedSummary['rules'] as $rule) {
    if ((int) $rule['bonus_basis_points'] <= 0) continue;
    $mixedWindows[] = array('source'=>'GLOBAL_IRAN','timezone'=>(string) $mixedPolicy['timezone'],'weekdays'=>$rule['weekdays'],'start'=>$rule['start'],'end'=>$rule['end'],'bonus_basis_points'=>(int) $rule['bonus_basis_points']);
}
$mixedPay = GoldenHourCalculator::calculate(4000, $mixedInstant, '2026-10-05 19:30:00', $mixedWindows, (string) $mixedPolicy['timezone']);
$check($mixedPay['eligible_minutes'] === 60 && $mixedPay['bonus_minor'] === 1200, 'The applied rows must pay the real 30% window, never 0%.');
$mixedProjection = GoldenHourTeacherWindowProjection::forPolicy($mixedPolicy, 'Asia/Tehran', new \DateTimeImmutable('2026-10-05 00:00:00', new \DateTimeZone('UTC')), 1, true);
$check($mixedProjection['state'] === 'active' && $mixedProjection['has_windows'] === true, 'The Teacher preview must agree that the bonus is active.');
$check($mixedProjection['percentage_label'] === '30' && (float) $mixedProjection['percentage'] === 30.0, 'The Teacher preview must show the effective 30% rate, not row 0.');
$mixedPayingInterval = null;
foreach ((array) ($mixedProjection['days'][0]['intervals'] ?? array()) as $interval) {
    if ((int) ($interval['minutes'] ?? 0) === $mixedPay['eligible_minutes'] && (string) ($interval['percentage_label'] ?? '') === '30') $mixedPayingInterval = $interval;
}
$check($mixedPayingInterval !== null, 'The Teacher preview must present the same 30% interval that pay applies.');

// A genuinely mixed policy is a labelled range, never a blended average that no window pays.
$twoRatePolicy = $mixedPolicy;
$twoRatePolicy['rules'][0]['bonus_basis_points'] = 1500;
$twoRateSummary = GoldenHourRule::effectiveBonus($twoRatePolicy, $mixedInstant);
$check($twoRateSummary['mixed'] === true && $twoRateSummary['min'] === 1500 && $twoRateSummary['max'] === 3000, 'Two paying rows must be summarised as a real range.');
$twoRateProjection = GoldenHourTeacherWindowProjection::forPolicy($twoRatePolicy, 'Asia/Tehran', new \DateTimeImmutable('2026-10-05 00:00:00', new \DateTimeZone('UTC')), 1, true);
$check($twoRateProjection['percentage_mixed'] === true && $twoRateProjection['percentage_label'] === '15–30', 'The Teacher preview must label a mixed policy as a range.');
$check($twoRateProjection['percentage'] === null, 'A mixed policy must not pretend to have one percentage.');
$rangePreview = GoldenHourRule::previewRangeText(4000, 'AUD', array(1500, 3000), 'Asia/Tehran');
$check(str_contains($rangePreview, 'A$46.00') && str_contains($rangePreview, 'A$52.00') && str_contains($rangePreview, '15%–30%'), 'A mixed preview must show the real window range.');
$check(!str_contains($rangePreview, 'A$49.00'), 'A mixed preview must not invent a blended rate.');

// An all-zero policy stays zero and inactive everywhere.
$allZeroPolicy = $mixedPolicy;
$allZeroPolicy['rules'][1]['bonus_basis_points'] = 0;
$allZeroSummary = GoldenHourRule::effectiveBonus($allZeroPolicy, $mixedInstant);
$check($allZeroSummary['enabled'] === false && $allZeroSummary['max'] === null, 'An all-zero rule set must stay disabled.');
$allZeroProjection = GoldenHourTeacherWindowProjection::forPolicy($allZeroPolicy, 'Asia/Tehran', new \DateTimeImmutable('2026-10-05 00:00:00', new \DateTimeZone('UTC')), 1, true);
$check($allZeroProjection['state'] === 'inactive' && $allZeroProjection['percentage_label'] === '0', 'An all-zero policy must stay inactive at 0%.');
$allZeroPay = GoldenHourCalculator::calculate(4000, $mixedInstant, '2026-10-05 19:30:00', array($window('22:00','23:00',0,array(1,2,3,4,5,6,7))), 'Asia/Tehran');
$check($allZeroPay['bonus_minor'] === 0 && $allZeroPay['total_minor'] === 4000, 'An all-zero policy must pay exactly the base amount.');

// A stored window definition may be blank or malformed. It is an unreadable record, not "no bonus",
// so it is refused with one controlled code that names the policy version and the window. It is
// never a native date-parsing error and never a silent zero.
$recordedDetail = static function (mixed $definitions, int $eligibleSeconds): array {
    return array(
        'lesson_id' => 4242, 'snapshot_id' => 99, 'snapshot_correction_id' => 0,
        'policy_setting_version' => 3, 'global_policy_setting_version' => 2,
        'policy_timezone' => 'Asia/Tehran',
        'lesson_starts_at_utc' => '2026-10-05 12:30:00', 'lesson_ends_at_utc' => '2026-10-05 13:30:00',
        'eligible_seconds' => $eligibleSeconds, 'eligible_minutes' => intdiv($eligibleSeconds, 60),
        'window_definitions' => $definitions,
        'calculation_outcome' => $eligibleSeconds > 0 ? 'bonus_applied' : 'no_eligible_overlap',
        'review_reason' => null,
    );
};
$readableWindow = array('source'=>'GLOBAL_IRAN','timezone'=>'Asia/Tehran','weekdays'=>array(1,2,3,4,5,6,7),'start'=>'16:00','end'=>'21:00','bonus_basis_points'=>2000);
foreach (array(
    'blank start' => array(array('start'=>'','end'=>'21:00') + $readableWindow),
    'blank end' => array(array('end'=>'') + $readableWindow),
    'unreadable start' => array(array('start'=>'quarter past four') + $readableWindow),
    'zero-length window' => array(array('start'=>'16:00','end'=>'16:00') + $readableWindow),
    'missing weekdays' => array(array('weekdays'=>array()) + $readableWindow),
    'unknown timezone' => array(array('timezone'=>'Not/AZone') + $readableWindow),
    'not a window' => array('16:00-21:00'),
) as $case => $definitions) {
    $refusal = null;
    try {
        GoldenHourPayService::recordedCalculation($recordedDetail($definitions, 3600), 4000);
        $failures[] = 'An unreadable recorded window must be refused: ' . $case;
    } catch (FinanceRefusalException $error) {
        $refusal = $error;
    } catch (Throwable $error) {
        $failures[] = 'An unreadable recorded window surfaced as ' . get_class($error) . ': ' . $case;
    }
    if ($refusal === null) continue;
    $check($refusal->reasonCode() === GoldenHourWindowDefinition::REFUSAL_CODE, 'The refusal must use the declared golden-hour window code: ' . $case);
    $check(str_contains($refusal->summary(), 'policy version 3') && str_contains($refusal->summary(), 'window 1'), 'The refusal must name the policy version and the window: ' . $case);
}
$blankRefusal = null;
try {
    GoldenHourPayService::recordedCalculation($recordedDetail(array(array('start'=>'','end'=>'') + $readableWindow), 3600), 4000);
} catch (FinanceRefusalException $error) {
    $blankRefusal = $error;
}
$check($blankRefusal !== null && str_contains($blankRefusal->summary(), 'start=<blank>'), 'A blank window must be named as blank in the refusal, never omitted.');

// The same malformed window is refused by the calculator before a single bonus minute is measured.
$calculatorRefusal = null;
try {
    GoldenHourCalculator::calculate(4000, '2026-10-05 12:30:00', '2026-10-05 13:30:00', array($window('', '21:00', 2000)), 'Asia/Tehran', 'policy version 3');
} catch (FinanceRefusalException $error) {
    $calculatorRefusal = $error;
} catch (Throwable $error) {
    $failures[] = 'The calculator surfaced ' . get_class($error) . ' instead of the declared refusal.';
}
$check($calculatorRefusal !== null && $calculatorRefusal->reasonCode() === GoldenHourWindowDefinition::REFUSAL_CODE, 'The calculator must refuse an invalid range before computing any bonus.');

// A readable recorded definition still pays exactly as before.
$recordedPaid = GoldenHourPayService::recordedCalculation($recordedDetail(array($readableWindow), 3600), 4000);
$check($recordedPaid['bonus_minor'] === 800 && $recordedPaid['total_minor'] === 4800 && $recordedPaid['eligible_minutes'] === 60, 'A readable recorded window must still pay its committed bonus.');
$check($recordedPaid['outcome'] === GoldenHourRule::OUTCOME_APPLIED && count($recordedPaid['window_definitions']) === 1, 'A readable recorded window must keep its definition and applied outcome.');
$recordedPartial = GoldenHourPayService::recordedCalculation($recordedDetail(array(array('start'=>'15:30','end'=>'16:30') + $readableWindow), 1800), 4000);
$check($recordedPartial['bonus_minor'] === 400 && $recordedPartial['eligible_minutes'] === 30, 'A readable recorded window must keep its proportional result.');

// A detail that already recorded zero eligible seconds restates zero from its own facts; it never
// needs an invented window and never reports a paying bonus.
$recordedZero = GoldenHourPayService::recordedCalculation($recordedDetail(null, 0), 4000);
$check($recordedZero['bonus_minor'] === 0 && $recordedZero['total_minor'] === 4000 && $recordedZero['window_definitions'] === null, 'A recorded zero-overlap detail must restate zero without inventing a window.');
$check($recordedZero['outcome'] === 'no_eligible_overlap', 'A recorded zero-overlap detail must keep its recorded outcome.');
$check(GoldenHourWindowDefinition::normalizeList(array(), 'policy version 3') === array(), 'A recorded empty definition list is a real record, not an unreadable one.');

// The migration may restore only the exact legacy window its own breakdown recorded.
$legacyBreakdown = array(array('basis_points'=>2000,'seconds'=>3600,'minutes'=>60,'bonus_minor'=>800,'window_start'=>'16:00','window_end'=>'21:00','weekdays'=>array(1,2,3,4,5)));
$restored = GoldenHourWindowDefinition::fromBreakdown($legacyBreakdown, 'AU', 'Australia/Brisbane');
$check($restored === array(array('source'=>'AU','timezone'=>'Australia/Brisbane','weekdays'=>array(1,2,3,4,5),'start'=>'16:00','end'=>'21:00','bonus_basis_points'=>2000)), 'The migration must restore exactly the legacy window its breakdown recorded.');
$check(GoldenHourWindowDefinition::fromBreakdown(array(array('basis_points'=>2000,'seconds'=>3600,'minutes'=>60,'bonus_minor'=>800,'window_start'=>'','window_end'=>'21:00','weekdays'=>array(1))), 'AU', 'Australia/Brisbane') === null, 'A blank legacy window must be reported, never invented.');
$check(GoldenHourWindowDefinition::fromBreakdown(array(), 'AU', 'Australia/Brisbane') === null, 'An empty breakdown cannot name a window and must not be reconstructed.');
$check(GoldenHourWindowDefinition::fromBreakdown($legacyBreakdown, 'AU', '') === null, 'A missing recorded timezone must not be replaced by a default.');
$check(GoldenHourWindowDefinition::fromBreakdown(array(array('basis_points'=>2000,'seconds'=>60,'minutes'=>1,'bonus_minor'=>13)), 'GLOBAL_IRAN', 'Asia/Tehran') === null, 'A breakdown that never recorded its times must not be reconstructed from a guess.');

// A late seam can attach to a Lesson the interim automation already presumed complete. Its capture
// must accept that canonical completion instead of recording a false "not finalised" debt, while the
// presumed-completion automation itself still requires its own exact reason.
foreach (array('teacher_confirmation','attendance_settlement','administrator_completion','operator_completion','operator_backfill') as $lateTrigger) {
    $check(LessonFinanceCaptureContext::acceptsCompletionReason($lateTrigger, 'canonical_lesson_presumed_completed'), 'The ' . $lateTrigger . ' seam must accept a presumed completion it can legitimately follow.');
    $check(LessonFinanceCaptureContext::acceptsCompletionReason($lateTrigger, 'canonical_lesson_completed'), 'The ' . $lateTrigger . ' seam must keep accepting a normally completed Lesson.');
}
$check(LessonFinanceCaptureContext::acceptsCompletionReason('presumed_completion', 'canonical_lesson_presumed_completed'), 'Presumed completion must capture against its own completion reason.');
$check(!LessonFinanceCaptureContext::acceptsCompletionReason('presumed_completion', 'canonical_lesson_completed'), 'Presumed completion must not claim an unrelated normal completion.');
$check(!LessonFinanceCaptureContext::acceptsCompletionReason('teacher_confirmation', 'lesson_cancelled'), 'An unrelated lifecycle reason must never satisfy the capture proof.');
$check(!LessonFinanceCaptureContext::acceptsCompletionReason('unknown_trigger', 'canonical_lesson_completed'), 'An unknown capture trigger must never satisfy the proof.');
$check(LessonFinanceCaptureContext::acceptsCompletionReason('legacy_intro_completion', 'legacy_intro_completed'), 'Legacy introductory completion must capture against its durable legacy completion proof.');
$check(!LessonFinanceCaptureContext::acceptsCompletionReason('legacy_intro_completion', 'canonical_lesson_completed'), 'A legacy introductory completion must not claim a canonical lifecycle reason.');
$check(!LessonFinanceCaptureContext::acceptsCompletionReason('teacher_confirmation', 'legacy_intro_completed'), 'A canonical completion seam must not accept a legacy introductory completion reason.');

if ($failures !== array()) {
    fwrite(STDERR, "Golden-hour pay unit failures:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "PASS golden-hour-pay-unit\n";
