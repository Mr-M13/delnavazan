<?php
use Delnavazan\Platform\Core\Application\Finance\GoldenHourTeacherWindowProjection;

$root = dirname(__DIR__);
require_once $root . '/src/Core/Application/Finance/GoldenHourRule.php';
require_once $root . '/src/Core/Application/Finance/FinanceRefusalException.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowDefinition.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowResolver.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourTeacherWindowProjection.php';

$assert = static function (bool $condition, string $message): void {
	if (!$condition) throw new RuntimeException($message);
};

$policy = array(
	'area' => 'GLOBAL_IRAN',
	'enabled' => true,
	'timezone' => 'UTC',
	'weekdays' => array(6),
	'start' => '10:00',
	'end' => '12:00',
	'periods' => array(array('start' => '10:00', 'end' => '12:00')),
	'bonus_basis_points' => 1000,
	'rules' => array(
		array('weekdays' => array(6, 7), 'start' => '10:00', 'end' => '12:00', 'bonus_basis_points' => 1000),
		array('weekdays' => array(1), 'start' => '18:00', 'end' => '20:00', 'bonus_basis_points' => 2000),
	),
	'rules_configured' => true,
	'configured' => true,
);

$projection = GoldenHourTeacherWindowProjection::forPolicy(
	$policy,
	'UTC',
	new DateTimeImmutable('2026-11-14 00:00:00', new DateTimeZone('UTC')),
	7,
	false
);

$byWeekday = array();
foreach ($projection['days'] as $day) $byWeekday[(int) $day['weekday']] = $day;

$assert(!empty($projection['configured']), 'A resolved policy must be marked configured.');
$assert(isset($byWeekday[6]) && $byWeekday[6]['intervals'][0]['start'] === '10:00' && $byWeekday[6]['intervals'][0]['end'] === '12:00', 'Saturday must use its own configured rule.');
$assert(isset($byWeekday[7]) && $byWeekday[7]['intervals'][0]['start'] === '10:00', 'Sunday must receive the weekend rule, not the first rule only.');
$assert(isset($byWeekday[1]) && $byWeekday[1]['intervals'][0]['start'] === '18:00' && $byWeekday[1]['intervals'][0]['end'] === '20:00', 'Monday must use its own configured rule.');
$assert(empty($byWeekday[2]['intervals']), 'A weekday with no configured rule must stay empty.');
$assert($byWeekday[6]['intervals'][0]['percentage_label'] === '10', 'The weekend rule must keep its own bonus percentage.');
$assert($byWeekday[1]['intervals'][0]['percentage_label'] === '20', 'The Monday rule must keep its own bonus percentage.');

$legacy = GoldenHourTeacherWindowProjection::forPolicy(
	array(
		'enabled' => false,
		'timezone' => 'UTC',
		'weekdays' => array(3),
		'start' => '09:00',
		'end' => '11:00',
		'periods' => array(array('start' => '09:00', 'end' => '11:00')),
		'bonus_basis_points' => 0,
		'rules' => array(),
	),
	'UTC',
	new DateTimeImmutable('2026-11-14 00:00:00', new DateTimeZone('UTC')),
	7,
	false
);
$legacyWednesday = null;
foreach ($legacy['days'] as $day) if ((int) $day['weekday'] === 3) $legacyWednesday = $day;
$assert($legacyWednesday !== null && $legacyWednesday['intervals'][0]['start'] === '09:00', 'A disabled bonus with configured legacy periods must still expose its designated windows.');

// A later row for the identical window replaces the earlier row instead of being displayed beside it.
$succession = GoldenHourTeacherWindowProjection::forPolicy(
	array(
		'enabled' => true,
		'timezone' => 'UTC',
		'weekdays' => array(6),
		'start' => '10:00',
		'end' => '12:00',
		'periods' => array(array('start' => '10:00', 'end' => '12:00')),
		'bonus_basis_points' => 2000,
		'rules' => array(
			array('weekdays' => array(6), 'start' => '10:00', 'end' => '12:00', 'bonus_basis_points' => 2000, 'effective_from' => '2026-01-01 00:00:00'),
			array('weekdays' => array(6), 'start' => '10:00', 'end' => '12:00', 'bonus_basis_points' => 1000, 'effective_from' => '2026-11-01 00:00:00'),
		),
		'rules_configured' => true,
		'configured' => true,
	),
	'UTC',
	new DateTimeImmutable('2026-11-14 00:00:00', new DateTimeZone('UTC')),
	7,
	false
);
$successionSaturday = null;
foreach ($succession['days'] as $day) if ((int) $day['weekday'] === 6) $successionSaturday = $day;
$assert($successionSaturday !== null && count($successionSaturday['intervals']) === 1 && $successionSaturday['intervals'][0]['percentage_label'] === '10', 'A superseded identical-window row must not be displayed beside the row that replaced it.');

// Regression: a 0% first row must never hide a later paying row, and a mixed policy is a range.
$mixedPolicy = array(
	'enabled' => true,
	'timezone' => 'UTC',
	'weekdays' => array(1, 2, 3, 4, 5, 6, 7),
	'start' => '10:00',
	'end' => '12:00',
	'periods' => array(array('start' => '10:00', 'end' => '12:00')),
	'bonus_basis_points' => 0,
	'rules' => array(
		array('weekdays' => array(6, 7), 'start' => '10:00', 'end' => '12:00', 'bonus_basis_points' => 0),
		array('weekdays' => array(1), 'start' => '18:00', 'end' => '20:00', 'bonus_basis_points' => 3000),
	),
	'rules_configured' => true,
	'configured' => true,
);
$mixed = GoldenHourTeacherWindowProjection::forPolicy(
	$mixedPolicy,
	'UTC',
	new DateTimeImmutable('2026-11-14 00:00:00', new DateTimeZone('UTC')),
	7,
	true
);
$assert($mixed['state'] === 'active' && $mixed['has_windows'] === true, 'A 0% first row must not be presented as an inactive bonus.');
$assert($mixed['percentage_label'] === '30' && (float) $mixed['percentage'] === 30.0, 'The preview must show the paying row, not row 0.');
$mixedByWeekday = array();
foreach ($mixed['days'] as $day) $mixedByWeekday[(int) $day['weekday']] = $day;
$assert($mixedByWeekday[1]['intervals'][0]['percentage_label'] === '30', 'The paying Monday row must keep its own rate.');
$assert($mixedByWeekday[6]['intervals'][0]['percentage_label'] === '0', 'A configured 0% row must still be shown truthfully at 0%.');
$assert($mixed['percentage_mixed'] === false, 'One paying row with a 0% row is not a range of paying rates.');

$twoRates = $mixedPolicy;
$twoRates['rules'][0]['bonus_basis_points'] = 1500;
$twoRateProjection = GoldenHourTeacherWindowProjection::forPolicy(
	$twoRates,
	'UTC',
	new DateTimeImmutable('2026-11-14 00:00:00', new DateTimeZone('UTC')),
	7,
	true
);
$assert($twoRateProjection['percentage_mixed'] === true && $twoRateProjection['percentage_label'] === '15–30', 'Two paying rows must be labelled as a real range.');
$assert($twoRateProjection['percentage'] === null, 'A mixed policy must not expose one blended percentage.');
$assert((float) $twoRateProjection['percentage_min'] === 15.0 && (float) $twoRateProjection['percentage_max'] === 30.0, 'The range bounds must be the real window rates.');

$allZero = GoldenHourTeacherWindowProjection::forPolicy(
	array(
		'enabled' => true,
		'timezone' => 'UTC',
		'weekdays' => array(1, 2, 3, 4, 5, 6, 7),
		'start' => '10:00',
		'end' => '12:00',
		'periods' => array(array('start' => '10:00', 'end' => '12:00')),
		'bonus_basis_points' => 0,
		'rules' => array(
			array('weekdays' => array(6), 'start' => '10:00', 'end' => '12:00', 'bonus_basis_points' => 0),
		),
		'rules_configured' => true,
		'configured' => true,
	),
	'UTC',
	new DateTimeImmutable('2026-11-14 00:00:00', new DateTimeZone('UTC')),
	7,
	true
);
$assert($allZero['state'] === 'inactive' && $allZero['percentage_label'] === '0', 'An all-zero rule set must stay inactive at 0%.');

echo "golden-hour-teacher-window-rules-unit: OK\n";
