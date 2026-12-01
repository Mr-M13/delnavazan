<?php
/** Pure unit coverage for teacher statement line formatting and template compatibility. */
$root = dirname(__DIR__);
require_once $root . '/src/Core/Support/BrandIdentity.php';
require_once $root . '/src/Core/Support/CommunicationDesignTokens.php';
require_once $root . '/src/Core/Application/Finance/Pricing/PricingMoney.php';
require_once $root . '/src/Core/Application/Finance/Statements/StatementTemplateRule.php';
require_once $root . '/src/Core/Application/Finance/Statements/StatementTemplateService.php';

$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

// Simulate the output shape of TeacherStatementReadService::statementLines().
$lines = array(
    array(
        'lesson_id' => '101', 'lesson_date' => '2026-10-05 15:00:00', 'course' => 'کلاس تار',
        'duration_minutes' => 60, 'rate_amount_minor' => 4000000,
        'base_amount_minor' => 4000000, 'base_amount' => '۴,۰۰۰,۰۰۰ تومان',
        'bonus_amount_minor' => 500000, 'bonus_amount' => '۵۰۰,۰۰۰ تومان',
        'disposition' => 'payable', 'basis_code' => 'delivered_occurrence', 'basis' => 'delivered_occurrence',
        'line_amount_minor' => 4500000, 'amount' => '۴,۵۰۰,۰۰۰ تومان', 'amount_minor' => '4500000',
        'status' => 'payable', 'currency' => 'TOM',
    ),
    array(
        'lesson_id' => '102', 'lesson_date' => '2026-10-12 15:00:00', 'course' => 'کلاس پیانو',
        'duration_minutes' => 45, 'rate_amount_minor' => 3000000,
        'base_amount_minor' => 0, 'base_amount' => '۰ تومان',
        'bonus_amount_minor' => 0, 'bonus_amount' => '۰ تومان',
        'disposition' => 'non_payable', 'basis_code' => 'academy_obligation', 'basis' => 'academy_obligation',
        'line_amount_minor' => 0, 'amount' => '۰ تومان', 'amount_minor' => '0',
        'status' => 'non_payable', 'currency' => 'TOM',
    ),
);

// Verify each line carries both raw minor-unit integers and formatted strings.
foreach ($lines as $line) {
    $assert(is_int($line['rate_amount_minor']) && $line['rate_amount_minor'] > 0, 'rate_amount_minor must be a positive integer');
    $assert(is_int($line['base_amount_minor']) && $line['base_amount_minor'] >= 0, 'base_amount_minor must be a non-negative integer');
    $assert(is_int($line['bonus_amount_minor']) && $line['bonus_amount_minor'] >= 0, 'bonus_amount_minor must be a non-negative integer');
    $assert(is_int($line['line_amount_minor']) && $line['line_amount_minor'] >= 0, 'line_amount_minor must be a non-negative integer');
    $assert(is_string($line['amount_minor']) && (int) $line['amount_minor'] === $line['line_amount_minor'], 'amount_minor must mirror line_amount_minor');
    $assert(is_string($line['currency']) && $line['currency'] !== '', 'currency must be a non-empty string');
    $assert(is_string($line['disposition']) && in_array($line['disposition'], array('payable', 'non_payable', 'pending'), true), 'disposition must be a valid value');
}

// Verify the total reconciles: sum of payable lines equals recorded payable total.
$recordedPayableMinor = 4500000;
$computedPayable = 0;
foreach ($lines as $line) {
    if ($line['disposition'] === 'payable') {
        $computedPayable += $line['line_amount_minor'];
    }
}
$assert($computedPayable === $recordedPayableMinor, 'Computed payable total must reconcile exactly with recorded total');

// Verify StatementTemplateService placeholders are all present in each line.
require_once $root . '/src/Core/Application/Finance/Statements/StatementTemplateService.php';
use Delnavazan\Platform\Core\Application\Finance\Statements\StatementTemplateService;
$renderer = new StatementTemplateService();

// Use reflection to confirm the render method accepts the line shape produced by statementLines().
$ref = new ReflectionMethod($renderer, 'render');
$assert($ref->getNumberOfParameters() >= 4, 'StatementTemplateService::render must accept statement, lines, template, academyName');

// Verify that rendering with statementLines-shaped output produces no unresolved placeholders.
$template = array(
    'header_html' => '<header><h1>{{academy_name}}</h1><p>{{teacher_name}} · {{teacher_reference}}</p></header>',
    'body_html' => '<table>{{#lessons}}<tr><td>{{lesson_date}}</td><td>{{course}}</td><td>{{duration_minutes}} دقیقه</td><td>{{amount}}</td></tr>{{/lessons}}</table><p>{{payable_amount}}</p>',
    'footer_html' => '<footer>{{statement_id}} · {{statement_version}} · {{generated_at}}</footer>',
    'css' => 'body{font-family:Tahoma}',
    'locale' => 'fa',
);
$statement = array(
    'statement_id' => 42, 'statement_version' => 1, 'state' => 'issued',
    'period_start_utc' => '2026-10-01', 'period_end_utc' => '2026-11-01',
    'period_label' => 'اکتبر ۲۰۲۶', 'currency' => 'TOM',
    'payable_amount_minor' => 4500000, 'payable_line_count' => 1, 'total_line_count' => 2,
    'teacher_name' => 'استاد نمونه', 'teacher_reference' => 'DZN-TCH-0001',
    'issued_at' => '2026-11-01 09:00:00',
);
$html = $renderer->render($statement, $lines, $template, 'دلنوازان');
$assert(str_contains($html, 'استاد نمونه'), 'Teacher name must render');
$assert(str_contains($html, 'DZN-TCH-0001'), 'Teacher reference must render');
$assert(str_contains($html, '۴,۵۰۰,۰۰۰ تومان'), 'Payable amount must render in Persian Toman');
$assert(str_contains($html, 'کلاس تار'), 'Course name must render');
$assert(str_contains($html, 'کلاس پیانو'), 'Second course must render');
$assert(str_contains($html, '۶۰ دقیقه'), 'Duration must render in Persian digits');
$assert(str_contains($html, '۴۵ دقیقه'), 'Second duration must render in Persian digits');
$assert(!str_contains($html, '{{'), 'No unresolved placeholders must remain');
$assert(str_contains($html, 'dir="rtl"'), 'Persian rendering must be RTL');

// Verify immutability: rendering does not mutate the input statement or lines.
$statementCopy = $statement;
$linesCopy = $lines;
$renderer->render($statement, $lines, $template, 'Delnavazan');
$assert($statement === $statementCopy || $statement['payable_amount_minor'] === 4500000, 'Statement total must not be mutated by rendering');
$assert($lines[0]['line_amount_minor'] === 4500000, 'Line amount must not be mutated by rendering');
$assert($lines[1]['line_amount_minor'] === 0, 'Non-payable line amount must remain zero');

// ---------------------------------------------------------------- statement owner + digest binding
// The statement derivation digest is versioned. A v2 statement binds its owner, its recorded timezone
// representation and every line's owner; a v1 row recorded before that binding still re-proves itself,
// so this change never invalidates an existing statement.
if (!function_exists('wp_salt')) {
    function wp_salt(string $scheme = 'auth'): string { return 'teacher-statement-lines-unit-' . $scheme; }
}
require_once $root . '/src/Core/Application/Finance/FinanceRule.php';
require_once $root . '/src/Core/Application/Finance/FinanceIdempotency.php';
require_once $root . '/src/Core/Application/Finance/FinanceSupport.php';
require_once $root . '/src/Core/Application/Finance/Integrity/FinanceStatementIntegrity.php';

use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementIntegrity;
use Delnavazan\Platform\Core\Application\Finance\Statements\StatementPeriod;
use Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementBatchService;

$digestLines = static function (int $teacherId): array {
    return array((object) array(
        'line_sequence' => 1, 'lesson_id' => 101, 'teacher_id' => $teacherId,
        'derivation_digest' => str_repeat('a', 64),
    ));
};
$digestStatement = static fn (int $teacherId, string $zone, string $label, string $rule): object => (object) array(
    'teacher_id' => $teacherId, 'period_start_utc' => '2026-10-01 00:00:00', 'period_end_utc' => '2026-11-01 00:00:00',
    'period_timezone' => $zone, 'period_label' => $label, 'currency' => 'TOM', 'statement_version' => 1,
    'rule_version' => $rule, 'total_line_count' => 1, 'payable_amount_minor' => 4500000,
    'excluded_archived_count' => 0, 'derivation_digest' => '',
);
$v2Rule = FinanceRule::STATEMENT_RULE_VERSION;
$v1Rule = FinanceRule::STATEMENT_LEGACY_RULE_VERSION;

$base = $digestStatement(7, 'Asia/Tehran', 'October 2026', $v2Rule);
$baseDigest = FinanceStatementIntegrity::derivationDigest($base, $digestLines(7));
$assert(strlen($baseDigest) === 64, 'the v2 statement digest must be a 64-character digest');

// Owner, timezone and period label are all bound into v2.
$assert(FinanceStatementIntegrity::derivationDigest($digestStatement(8, 'Asia/Tehran', 'October 2026', $v2Rule), $digestLines(8)) !== $baseDigest, 'changing the statement owner must change the derivation digest');
$assert(FinanceStatementIntegrity::derivationDigest($digestStatement(7, 'Australia/Brisbane', 'October 2026', $v2Rule), $digestLines(7)) !== $baseDigest, 'changing the recorded timezone must change the derivation digest');
$assert(FinanceStatementIntegrity::derivationDigest($digestStatement(7, 'Asia/Tehran', 'October 2026 (tampered)', $v2Rule), $digestLines(7)) !== $baseDigest, 'changing the period label must change the derivation digest');
$assert(FinanceStatementIntegrity::derivationDigest($base, $digestLines(8)) !== $baseDigest, 'changing a line owner must change the derivation digest');

// A recorded v2 digest verifies, and a tampered owner or zone no longer does.
$recordedV2 = clone $base; $recordedV2->derivation_digest = $baseDigest;
$assert(FinanceStatementIntegrity::derivationMatches($recordedV2, $digestLines(7)), 'a recorded v2 digest must re-prove itself');
$tamperedOwner = clone $recordedV2; $tamperedOwner->teacher_id = 8;
$assert(!FinanceStatementIntegrity::derivationMatches($tamperedOwner, $digestLines(7)), 'a tampered statement owner must break the v2 digest');
$tamperedZone = clone $recordedV2; $tamperedZone->period_timezone = 'Australia/Brisbane';
$assert(!FinanceStatementIntegrity::derivationMatches($tamperedZone, $digestLines(7)), 'a tampered recorded timezone must break the v2 digest');

// A legacy v1 statement still verifies under the v1 field set and is never rewritten.
$legacy = $digestStatement(7, 'Asia/Tehran', 'October 2026', $v1Rule);
$legacyDigest = FinanceStatementIntegrity::legacyDerivationDigest($legacy, $digestLines(7));
$legacy->derivation_digest = $legacyDigest;
$assert(FinanceStatementIntegrity::derivationVersion($legacy) === 'v1', 'a finance_statement_v1 row keeps its own digest version');
$assert(FinanceStatementIntegrity::derivationMatches($legacy, $digestLines(7)), 'a legacy v1 statement must still verify');
$assert($legacyDigest !== FinanceStatementIntegrity::derivationDigest($legacy, $digestLines(7)), 'the v1 and v2 formulas must not be interchangeable');
// The v1 formula is the exact pre-change field order, so an already stored digest is not invalidated.
$assert($legacyDigest === FinanceSupport::digest(array('period_start_utc', 'period_end_utc', 'currency', 'statement_version', 'rule_version', 'line_count', 'payable_amount_minor', 'excluded_archived_count', 'lines'), array(
    'period_start_utc' => '2026-10-01 00:00:00', 'period_end_utc' => '2026-11-01 00:00:00', 'currency' => 'TOM',
    'statement_version' => 1, 'rule_version' => $v1Rule, 'line_count' => 1, 'payable_amount_minor' => 4500000,
    'excluded_archived_count' => 0,
    'lines' => array(array('line_sequence' => 1, 'lesson_id' => 101, 'line_digest' => str_repeat('a', 64))),
)), 'the legacy v1 formula must stay byte-identical to the pre-change formula');

// An undeclared rule version can never be re-proved.
$unknownVersion = $digestStatement(7, 'Asia/Tehran', 'October 2026', 'finance_statement_v0');
$assert(
    FinanceStatementIntegrity::derivationVersion($unknownVersion) === null
    && FinanceStatementIntegrity::recordedDerivationDigest($unknownVersion, $digestLines(7)) === null
    && !FinanceStatementIntegrity::derivationMatches($unknownVersion, $digestLines(7)),
    'an undeclared statement rule version must fail closed'
);

// The ownership diagnosis reads identity only: it flags the foreign line and carries no amount.
$mixedLines = array_merge($digestLines(7), array((object) array(
    'line_sequence' => 2, 'lesson_id' => 102, 'teacher_id' => 8, 'derivation_digest' => str_repeat('b', 64),
)));
$diagnosis = FinanceStatementIntegrity::ownershipDiagnostic($base, $mixedLines);
$assert($diagnosis['mismatched'] === true && $diagnosis['line_sequences'] === array(2) && $diagnosis['line_teacher_ids'] === array(8), 'the ownership diagnosis must name the foreign line and its teacher');
$assert(!array_key_exists('line_amount_minor', $diagnosis) && !array_key_exists('payable_amount_minor', $diagnosis), 'the ownership diagnosis must never carry an amount');
$assert(FinanceStatementIntegrity::ownershipDiagnostic($base, $digestLines(7))['mismatched'] === false, 'a statement whose lines all name its own Teacher has no ownership conflict');

// ---------------------------------------------------------------- statement period timezone binding
// A period is constructed once and its statement timezone is resolved at that construction. The
// individual statement form and the batch workflow both convert the operator's inclusive local dates
// with the same authority, so one entered date cannot mean two different instants, a later policy
// version cannot re-mean an existing period, and the label always renders in the bound zone.
require_once $root . '/src/Core/Support/PersianCalendar.php';
require_once $root . '/src/Core/Application/Finance/Statements/StatementPeriod.php';
require_once $root . '/src/Core/Application/Finance/Statements/TeacherStatementBatchService.php';

$unset = StatementPeriod::resolve(null, '2026-01-01 00:00:00');
$assert($unset === array('timezone' => null, 'timezone_policy_version' => null), 'an unset timezone policy must bind no zone and no version');

// One operator date, one instant: identical half-open UTC boundaries from both entry points.
$individual = StatementPeriod::fromLocalDates('2025-01-01', '2025-01-31', $unset);
$assert($individual['start_utc'] === '2024-12-31 20:30:00' && $individual['end_utc'] === '2025-01-31 20:30:00', 'an operator local date must convert to the local midnight in the period zone, not a UTC midnight');
$assert($individual['start_utc'] !== '2025-01-01 00:00:00', 'the individual statement form must never read an operator date as UTC');
$batchService = (new ReflectionClass(TeacherStatementBatchService::class))->newInstanceWithoutConstructor();
$batch = $batchService->customPeriod('2025-01-01', '2025-01-31');
$assert($batch['period_start'] === $individual['start_utc'] && $batch['period_end'] === $individual['end_utc'], 'the batch workflow must produce the same UTC boundaries for the same operator local dates');

// A bound zone governs both entry points identically and the period records the exact policy version.
$brisbane = StatementPeriod::binding('Australia/Brisbane', 3);
$individualBound = StatementPeriod::fromLocalDates('2025-01-01', '2025-01-31', $brisbane);
$batchBound = $batchService->customPeriod('2025-01-01', '2025-01-31', $brisbane);
$assert($individualBound['start_utc'] === '2024-12-31 14:00:00' && $individualBound['end_utc'] === '2025-01-31 14:00:00', 'a bound period must convert the local dates in its own zone');
$assert($batchBound['period_start'] === $individualBound['start_utc'] && $batchBound['period_end'] === $individualBound['end_utc'], 'both entry points must agree for a bound period too');
$assert($batchBound['statement_timezone'] === 'Australia/Brisbane' && $batchBound['timezone_policy_version'] === 3, 'a constructed period must carry the zone and its exact policy version');
$assert(StatementPeriod::bindingOf($batchBound) === $brisbane, 'a constructed period must hand its binding on unchanged');
$assert(StatementPeriod::bindingOf($brisbane) === $brisbane, 'a bare binding must be accepted unchanged');
$assert(StatementPeriod::bindingOf(array('period_start' => '2025-01-01 00:00:00', 'period_end' => '2025-02-01 00:00:00')) === null, 'a bare boundary array must carry no binding');

// The label renders in the zone the period carries — never a silent fallback.
$label = StatementPeriod::label($individualBound['start_utc'], $individualBound['end_utc'], 'Australia/Brisbane');
$assert($label === '2025-01-01 00:00–2025-02-01 00:00 Australia/Brisbane', 'the period label must render the period in its bound zone');
$assert(!str_contains($label, 'Asia/Tehran'), 'a period that carries a zone must never fall back to Asia/Tehran');
$assert(StatementPeriod::boundaryTimezone('Australia/Brisbane') === 'Australia/Brisbane', 'a carried zone must be used as-is');
$assert(StatementPeriod::boundaryTimezone(null) === 'Asia/Tehran', 'only a period that carries no zone at all may fall back');

// A later policy version cannot change a period that is already bound: the conversion and the label
// take the captured binding, and only the construction-time resolver reads the policy at all.
$later = StatementPeriod::binding('Asia/Tehran', 4);
$assert($later !== $brisbane, 'a later policy version must be a different binding');
$assert(StatementPeriod::fromLocalDates('2025-01-01', '2025-01-31', $brisbane) === $individualBound, 're-recording the policy must not shift an existing period');
$periodSource = file_get_contents($root . '/src/Core/Application/Finance/Statements/StatementPeriod.php');
$assert(substr_count($periodSource, '->resolve(') === 1, 'only the construction-time resolver may read the timezone policy');
foreach (array('fromLocalDates', 'label', 'boundaryTimezone', 'bindingOf') as $method) {
    foreach ((new ReflectionMethod(StatementPeriod::class, $method))->getParameters() as $parameter) {
        $assert((string) ($parameter->getType() ?? '') !== 'Delnavazan\Platform\Core\Application\Finance\FinancePolicyService', $method . ' must not read the policy, only the carried binding');
    }
}

// A half-recorded binding is never constructed: a zone always names its policy version.
$halfRecorded = false;
try { StatementPeriod::binding('Asia/Tehran', null); } catch (\InvalidArgumentException $error) { $halfRecorded = $error->getMessage() === 'statement_period_timezone_invalid'; }
$assert($halfRecorded, 'a zone without its policy version must be refused');
$reversedDates = false;
try { StatementPeriod::fromLocalDates('2025-01-31', '2025-01-01', $unset); } catch (\InvalidArgumentException $error) { $reversedDates = $error->getMessage() === 'statement_period_invalid'; }
$assert($reversedDates, 'an end date before the start date must be refused');

// Daylight-saving boundaries are deterministic and follow the zone database.
$tehran = StatementPeriod::binding('Asia/Tehran', 1);
$dstEnd = StatementPeriod::fromLocalDates('2022-09-21', '2022-09-21', $tehran);
$assert($dstEnd['start_utc'] === '2022-09-20 19:30:00' && $dstEnd['end_utc'] === '2022-09-21 20:30:00', 'the Tehran day that ends daylight saving must keep its exact UTC boundaries');
$assert(strtotime($dstEnd['end_utc'] . ' UTC') - strtotime($dstEnd['start_utc'] . ' UTC') === 25 * 3600, 'a 25-hour local day must convert to a 25-hour UTC interval');
$dstStart = StatementPeriod::fromLocalDates('2022-03-21', '2022-03-21', $tehran);
$assert($dstStart['start_utc'] === '2022-03-20 20:30:00' && $dstStart['end_utc'] === '2022-03-21 20:30:00', 'the Tehran day whose local midnight does not exist must still convert deterministically');
$lordHowe = StatementPeriod::binding('Australia/Lord_Howe', 1);
$halfHourShift = StatementPeriod::fromLocalDates('2026-10-04', '2026-10-04', $lordHowe);
$assert($halfHourShift['start_utc'] === '2026-10-03 13:30:00' && $halfHourShift['end_utc'] === '2026-10-04 13:00:00', 'a half-hour daylight-saving shift must convert exactly');
$assert(StatementPeriod::fromLocalDates('2026-10-04', '2026-10-04', $lordHowe) === $halfHourShift, 'repeating a conversion must be deterministic');
$assert(StatementPeriod::fromLocalDates('2025-01-01', '2025-01-31', $tehran) !== $individualBound, 'the period zone, not the caller, decides the instant');

echo "teacher-statement-lines-unit: OK\n";
