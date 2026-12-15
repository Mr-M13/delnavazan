<?php
/**
 * Pure unit coverage for the waiting-list date/deadline math: the requested-time UTC normaliser,
 * the T-3h no-match deadline, and the next-occurrence weekday computation used by reactivation.
 */
namespace {
    $root = dirname(__DIR__);
    require_once $root . '/src/Core/Application/AvailabilityLocalTime.php';
    require_once $root . '/src/Core/Application/Normalizer.php';
    require_once $root . '/src/Core/Application/RequestedTimeNormalizer.php';
    require_once $root . '/src/Core/Application/WaitingListService.php';

    use Delnavazan\Platform\Core\Application\RequestedTimeNormalizer;
    use Delnavazan\Platform\Core\Application\WaitingListService;

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
    $weekday = static fn(string $date): int => (int) (new DateTimeImmutable($date . ' 12:00:00', new DateTimeZone('UTC')))->format('N');

    // The reactivation path reuses the same normaliser the submission path uses (Tehran = UTC+03:30, no DST).
    $normalized = RequestedTimeNormalizer::normalize(array('local_date' => '2026-12-16', 'local_start_time' => '17:00', 'timezone' => 'Asia/Tehran'), 30, 15);
    $assert($normalized['starts_at_utc'] === '2026-12-16 13:30:00', 'Tehran 17:00 must normalise to 13:30 UTC.');
    $assert($normalized['instructional_ends_at_utc'] === '2026-12-16 14:00:00', 'A 30-minute instructional window must end at 14:00 UTC.');
    $assert($normalized['occupied_ends_at_utc'] === '2026-12-16 14:15:00', 'A 15-minute buffer must extend occupancy to 14:15 UTC.');

    // The no-match notice is due three hours before the start — or immediately when already past.
    $assert(WaitingListService::noMatchNotifyAt('2026-12-20 17:00:00', '2026-12-19 10:00:00') === '2026-12-20 14:00:00', 'The deadline must be T-3h when the retirement is early.');
    $assert(WaitingListService::noMatchNotifyAt('2026-12-20 17:00:00', '2026-12-20 16:00:00') === '2026-12-20 16:00:00', 'A retirement inside T-3h must notify immediately.');
    $assert(WaitingListService::noMatchNotifyAt('2026-12-20 17:00:00', '2026-12-20 18:00:00') === '2026-12-20 18:00:00', 'A retirement after the start must notify immediately.');
    $assert(WaitingListService::noMatchNotifyAt('not-a-date', '2026-12-19 10:00:00') === '2026-12-19 10:00:00', 'An unparsable start must fall back to immediate notification.');

    // Reactivation defaults to the next occurrence of the original weekday, strictly after the original date.
    $next = WaitingListService::nextOccurrenceDate('2020-01-06', '17:00', 'Asia/Tehran'); // Monday
    $assert($weekday($next) === 1, 'The next occurrence must keep the original Monday weekday.');
    $assert($next > '2020-01-06', 'The next occurrence must be strictly after the original date.');

    $nextFriday = WaitingListService::nextOccurrenceDate('2020-01-10', '17:00', 'Asia/Tehran'); // Friday
    $assert($weekday($nextFriday) === 5, 'The next occurrence must keep the original Friday weekday.');
    $assert($nextFriday > '2020-01-10', 'The Friday occurrence must be strictly after the original date.');

    echo "Waiting-list unit passed\n";
}
