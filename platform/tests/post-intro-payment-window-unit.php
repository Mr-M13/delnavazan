<?php
/** Pure unit coverage for the five-week post-introductory payment window and late-payment scheduling. */
namespace {
    require_once dirname(__DIR__) . '/src/Core/Application/EmergencySuspensionPolicy.php';
    require_once dirname(__DIR__) . '/src/Core/Application/EmergencySuspensionService.php';
    require_once dirname(__DIR__) . '/src/Core/Application/CanonicalContinuationValidator.php';
    require_once dirname(__DIR__) . '/src/Core/Application/CanonicalContinuationRule.php';
    require_once dirname(__DIR__) . '/src/Core/Application/CommercialPatternService.php';

    use Delnavazan\Platform\Core\Application\CanonicalContinuationRule;
    use Delnavazan\Platform\Core\Application\CommercialPatternService;

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
    $throws = static function (callable $fn, string $expected): bool {
        try {
            $fn();
            return false;
        } catch (\Throwable $error) {
            return $error->getMessage() === $expected;
        }
    };

    // The payment link is open for five weeks after the introductory occurrence boundary,
    // independent of the expected first regular slot.
    $assert(CanonicalContinuationRule::HOLD_DAYS === 35, 'the payment window is five weeks');
    $assert(CanonicalContinuationRule::expiresAt('2026-11-24 18:15:00') === '2026-12-29 18:15:00', 'expiry is exactly five weeks after the intro ends');

    // Reservations recorded before this change keep their thirty-day or earlier six-day expiry.
    $assert(CanonicalContinuationRule::previousExpiresAt('2026-11-24 18:15:00') === '2026-12-24 18:15:00', 'the previous window keeps its thirty-day expiry');
    $assert(CanonicalContinuationRule::legacyExpiresAt('2026-11-24 18:15:00', '2026-11-30 18:15:00') === '2026-11-30 18:15:00', 'legacy expiry keeps the six-day boundary');
    $assert(CanonicalContinuationRule::legacyExpiresAt('2026-11-24 18:15:00', '2026-12-01 17:45:00') === '2026-11-30 18:15:00', 'legacy expiry still prefers the earlier regular slot');
    $assert(CanonicalContinuationRule::acceptsFrozenExpiry('2026-12-29 18:15:00', '2026-11-24 18:15:00', '2026-11-30 18:15:00'), 'the current five-week expiry is accepted');
    $assert(CanonicalContinuationRule::acceptsFrozenExpiry('2026-12-24 18:15:00', '2026-11-24 18:15:00', '2026-11-30 18:15:00'), 'the previous thirty-day expiry stays valid');
    $assert(CanonicalContinuationRule::acceptsFrozenExpiry('2026-11-30 18:15:00', '2026-11-24 18:15:00', '2026-11-30 18:15:00'), 'the legacy six-day expiry stays valid');

    // A reusable pattern anchored on the authorised wall clock.
    $service = (new ReflectionClass(CommercialPatternService::class))->newInstanceWithoutConstructor();
    $pattern = (object) array(
        'schedule_timezone' => 'Europe/Amsterdam',
        'anchor_local_wall_date' => '2026-03-01',
        'local_wall_time' => '10:00:00',
        'duration_minutes' => 30,
        'buffer_minutes' => 15,
    );

    // Without a lower bound the committed anchor is preserved exactly.
    $anchored = $service->intervalsFor($pattern, 2);
    $assert($anchored[0]['starts_at_utc'] === '2026-03-01 09:00:00', 'the anchor occurrence is preserved without a bound');
    $assert($anchored[0]['interval_sequence'] === 1, 'the first anchored interval is sequence one');

    // Paying before the anchor keeps the anchor.
    $early = $service->intervalsFor($pattern, 1, '2026-02-28 00:00:00');
    $assert($early[0]['starts_at_utc'] === '2026-03-01 09:00:00', 'a payment before the anchor keeps the anchor occurrence');

    // Paying exactly at the anchor keeps that occurrence (the bound is inclusive).
    $onTime = $service->intervalsFor($pattern, 1, '2026-03-01 09:00:00');
    $assert($onTime[0]['starts_at_utc'] === '2026-03-01 09:00:00', 'a payment at the anchor keeps that occurrence');

    // Paying after the expected slot starts at the NEXT weekly occurrence, never a past lesson.
    $late = $service->intervalsFor($pattern, 2, '2026-03-02 00:00:00');
    $assert($late[0]['starts_at_utc'] === '2026-03-08 09:00:00', 'a late payment starts at the next weekly occurrence');
    $assert($late[0]['local_wall_date'] === '2026-03-08', 'the shifted occurrence carries its own local date');
    $assert($late[0]['interval_sequence'] === 1, 'the shifted schedule restarts its own sequence');
    $assert($late[1]['starts_at_utc'] === '2026-03-15 09:00:00', 'later occurrences continue weekly from the shift');

    // Daylight saving keeps the agreed local wall clock while the UTC instant moves.
    $dst = $service->intervalsFor($pattern, 5);
    $assert($dst[3]['starts_at_utc'] === '2026-03-22 09:00:00', 'the occurrence before the DST change keeps its UTC offset');
    $assert($dst[4]['starts_at_utc'] === '2026-03-29 08:00:00', 'the DST occurrence moves by one UTC hour');
    foreach ($dst as $row) {
        $assert($row['local_wall_time'] === '10:00:00', 'every occurrence keeps the agreed local wall clock');
    }

    // Malformed or unreachable bounds fail closed instead of inventing a schedule.
    $assert($throws(static fn() => $service->intervalsFor($pattern, 1, 'not-a-date'), 'commercial_pattern_not_before_invalid'), 'an invalid lower bound is refused');
    $assert($throws(static fn() => $service->intervalsFor($pattern, 1, '2037-01-01 00:00:00'), 'commercial_pattern_not_before_unreachable'), 'an unreachable lower bound is refused');
    $assert($throws(static fn() => $service->intervalsFor($pattern, 0), 'Controlled committed session count required'), 'an invalid session count is refused');
}
