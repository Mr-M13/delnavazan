<?php
/**
 * Overview dual-timezone clock: the Academy time is dominant, the class's own
 * timezone is secondary, and an unsaved or invalid Academy policy never leaks the
 * policy default into the dashboard.
 */
require dirname(__DIR__) . '/src/Core/Application/BookingAvailabilityPolicy.php';
require dirname(__DIR__) . '/src/Core/Application/AcademyClock.php';
require dirname(__DIR__) . '/src/Admin/Controller/AcademyOperationsController.php';

use Delnavazan\Platform\Admin\Controller\AcademyOperationsController;
use Delnavazan\Platform\Core\Application\AcademyClock;

$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$dual = new ReflectionMethod(AcademyOperationsController::class, 'dualClock');
$dual->setAccessible(true);
$classClock = new ReflectionMethod(AcademyOperationsController::class, 'classClock');
$classClock->setAccessible(true);
$short = new ReflectionMethod(AcademyOperationsController::class, 'zoneShortLabel');
$short->setAccessible(true);

$reset = static function (): void {
    AcademyClock::reset();
    $reflection = new ReflectionProperty(AcademyOperationsController::class, 'academyTodayCache');
    $reflection->setAccessible(true);
    $reflection->setValue(null, null);
};

// The WordPress seams this resolver reads. A saved policy arrives through get_option;
// the site timezone is the fallback whenever no valid Academy zone is persisted.
$GLOBALS['dzn_test_policy_option'] = array();
if (!function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed {
        $stored = $GLOBALS['dzn_test_policy_option'] ?? null;
        return $name === 'dzn_booking_availability_policy' && is_array($stored) ? $stored : $default;
    }
}
if (!function_exists('wp_timezone_string')) {
    function wp_timezone_string(): string { return 'Europe/London'; }
}

$instant = new DateTimeImmutable('2026-10-24 09:00:00', new DateTimeZone('UTC'));

// 1. No saved Academy policy: the site timezone is used, never the policy default.
$reset();
$clock = $dual->invoke(null, $instant, 'Asia/Tehran', false);
$expect($clock['zone'] === 'London', 'An unsaved Academy policy must fall back to the site timezone, not Asia/Tehran');
$expect($clock['time'] === '10:00', 'The dominant time must use the resolved Academy clock');
$expect($clock['local'] === '12:30 Tehran', 'The secondary clock must show the class zone');
$expect($clock['title'] === 'Academy time: Sat 24 Oct 2026, 10:00 (Europe/London) · class time: Sat 24 Oct 2026, 12:30 (Asia/Tehran)', 'The row title must name both full zones');

// 2. A saved Academy policy is authoritative, even when the site timezone differs.
$GLOBALS['dzn_test_policy_option'] = array('academy_timezone' => 'Australia/Brisbane');
$reset();
$clock = $dual->invoke(null, $instant, 'Asia/Tehran', false);
$expect($clock['zone'] === 'Brisbane', 'A saved Academy policy must dominate the site timezone');
$expect($clock['time'] === '19:00', 'Brisbane is the dominant clock when the policy names it');
$expect($clock['local'] === '12:30 Tehran', 'The class zone stays secondary under the Academy time');

// 3. The same zone is never printed twice.
$reset();
$clock = $dual->invoke(null, $instant, 'Australia/Brisbane', false);
$expect($clock['local'] === '', 'A class already in the Academy zone must not repeat itself');

// 4. An unknown class zone is omitted instead of guessed.
$reset();
$clock = $dual->invoke(null, $instant, 'Not/AZone', false);
$expect($clock['local'] === '', 'An invalid class zone must not invent a secondary clock');
$expect($clock['zone'] === 'Brisbane', 'The Academy clock must still render when the class zone is invalid');

// 5. A different local calendar day is dated, so a rollover is never ambiguous.
$reset();
$late = new DateTimeImmutable('2026-10-24 14:30:00', new DateTimeZone('UTC'));
$clock = $dual->invoke(null, $late, 'Asia/Tehran', true);
$expect($clock['zone'] === 'Brisbane · 25 Oct', 'A future row carries its Academy date');
$expect($clock['local'] === '24 Oct 18:00 Tehran', 'A local previous-day time carries its local date');

// 6. Unknown instants stay empty; the caller keeps its own fallback label.
$expect($dual->invoke(null, null, 'Asia/Tehran', false) === array('time' => '', 'zone' => '', 'local' => '', 'title' => ''), 'An unresolved instant must return empty strings, not an invented time');

// 7. Class rows: the Academy time is dominant and the class zone is secondary.
$reset();
$row = (object) array('schedule_starts_at_utc' => '2026-10-24 09:00:00', 'schedule_timezone' => 'Asia/Tehran', 'schedule_label' => '2026-10-24 · 18:30 Asia/Tehran');
$clock = $classClock->invoke(null, $row);
$expect($clock['time'] === '19:00' && $clock['zone'] === 'Brisbane · 24 Oct', 'A dated class row must show the Academy time and date');
$expect($clock['local'] === '12:30 Tehran', 'A class row must show the class timezone beneath the Academy time');

$unscheduled = (object) array('schedule_starts_at_utc' => '', 'schedule_timezone' => '', 'schedule_label' => 'Not scheduled');
$expect($classClock->invoke(null, $unscheduled)['time'] === 'Not scheduled', 'A row without an instant must keep its existing label');

// 8. Short zone labels stay readable and never rewrite fixed offsets.
$expect($short->invoke(null, 'Australia/Brisbane') === 'Brisbane', 'A region zone must render as its city');
$expect($short->invoke(null, 'America/Argentina/Buenos_Aires') === 'Buenos Aires', 'A nested zone must render its last segment');
$expect($short->invoke(null, 'UTC') === 'UTC', 'UTC must stay UTC');
$expect($short->invoke(null, '+10:00') === '+10:00', 'A fixed offset must stay a fixed offset');

// 9. An invalid stored Academy zone falls back instead of becoming the policy default.
$GLOBALS['dzn_test_policy_option'] = array('academy_timezone' => 'Not/AZone');
$reset();
$clock = $dual->invoke(null, $instant, 'Asia/Tehran', false);
$expect($clock['zone'] === 'London', 'An invalid stored Academy zone must fall back to the site timezone');

// 10. A policy row without an academy_timezone key is not an Academy decision.
$GLOBALS['dzn_test_policy_option'] = array('quiet_start' => '02:00:00');
$reset();
$clock = $dual->invoke(null, $instant, 'Asia/Tehran', false);
$expect($clock['zone'] === 'London', 'A policy row without an Academy zone must not adopt the policy default');

// 11. A requested slot keeps the learner clock and adds the Academy clock.
$requested = new ReflectionMethod(AcademyOperationsController::class, 'requestedClock');
$requested->setAccessible(true);
$GLOBALS['dzn_test_policy_option'] = array('academy_timezone' => 'Australia/Brisbane');
$reset();
$expect(
    $requested->invoke(null, array('requested_time' => '2026-12-01 09:00 · Asia/Tehran', 'requested_time_utc' => '2026-12-01 05:30:00')) === '2026-12-01 09:00 · Asia/Tehran · 15:30 Brisbane',
    'A requested slot must show the Academy clock beside the learner clock'
);
$expect(
    $requested->invoke(null, array('requested_time' => '2026-12-01 09:00 · Asia/Tehran', 'requested_time_utc' => '2026-12-01 20:30:00')) === '2026-12-01 09:00 · Asia/Tehran · 2 Dec 06:30 Brisbane',
    'A requested slot that falls on the next Academy day must carry that date'
);
$expect(
    $requested->invoke(null, array('requested_time' => '2026-12-01 09:00 · Asia/Tehran')) === '2026-12-01 09:00 · Asia/Tehran',
    'A requested slot without a UTC identity must keep its existing label'
);

// 12. One Academy clock: every admin surface resolves through the same place.
$GLOBALS['dzn_test_policy_option'] = array('academy_timezone' => 'Australia/Brisbane');
$reset();
$expect(AcademyClock::identifier() === 'Australia/Brisbane', 'AcademyClock must expose the saved Academy zone');
$expect(AcademyClock::timezone()->getName() === 'Australia/Brisbane', 'AcademyClock must build the matching DateTimeZone');
$expect(AcademyClock::identifier() === 'Australia/Brisbane', 'The resolved Academy zone must be stable within a request');
$expect(AcademyClock::recorded() === true, 'A saved Academy zone must report itself as recorded');
$GLOBALS['dzn_test_policy_option'] = array();
$reset();
$expect(AcademyClock::identifier() === 'Europe/London' && AcademyClock::timezone()->getName() === 'Europe/London', 'Without a saved policy AcademyClock must fall back to the site timezone');
$expect(AcademyClock::recorded() === false, 'An inherited site timezone must never report itself as a recorded Academy zone');
$GLOBALS['dzn_test_policy_option'] = array('academy_timezone' => 'Not/AZone');
$reset();
$expect(AcademyClock::recorded() === false, 'An invalid stored zone must not report itself as recorded');

echo "PASS Overview dual timezone: Academy-dominant clock with the class zone beneath it\n";
