<?php
/**
 * Pure unit harness for the Phase 3 Academy intro tables.
 *
 * Every assertion here is presentation/classification arithmetic that must not need WordPress or
 * a database. The table read itself is proved by the disposable MariaDB rebook/snapshot runtimes.
 */
$root = dirname(__DIR__);
require_once $root . '/src/Core/Application/EmergencySuspensionPolicy.php';
require_once $root . '/src/Core/Application/EmergencySuspensionService.php';
require_once $root . '/src/Core/Application/CanonicalContinuationValidator.php';
require_once $root . '/src/Core/Application/CanonicalContinuationRule.php';
require_once $root . '/src/Core/Application/Finance/FinanceRefusalException.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourRule.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowDefinition.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowResolver.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourCalculator.php';
require_once $root . '/src/Core/Application/NotificationDeliveryStatusReadService.php';
require_once $root . '/src/Core/Application/AcademyTableSort.php';
require_once $root . '/src/Core/Application/AcademyTabReadService.php';
require_once $root . '/src/Core/Application/AcademyIntroCommandService.php';

use Delnavazan\Platform\Core\Application\AcademyIntroCommandService;
use Delnavazan\Platform\Core\Application\AcademyTableSort;
use Delnavazan\Platform\Core\Application\AcademyTabReadService as Read;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourRule;
use Delnavazan\Platform\Core\Application\NotificationDeliveryStatusReadService as Status;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

$now = '2026-12-13 12:00:00';

// Coordination urgency: needing a Teacher outranks waiting for the offered Teacher, and an
// imminent/passed requested time outranks a later one.
$assert(Read::coordinationUrgency(array('awaiting_state' => 'needs_teacher', 'first_requested_utc' => '2026-12-13 13:00:00'), $now) === 0, 'Needs Teacher within 24h must be the top urgency');
$assert(Read::coordinationUrgency(array('awaiting_state' => 'needs_teacher', 'first_requested_utc' => '2026-12-20 13:00:00'), $now) === 1, 'Needs Teacher further out must follow');
$assert(Read::coordinationUrgency(array('awaiting_state' => 'awaiting_teacher', 'first_requested_utc' => '2026-12-13 13:00:00'), $now) === 2, 'Awaiting Teacher within 24h must follow a missing Teacher');
$assert(Read::coordinationUrgency(array('awaiting_state' => 'awaiting_teacher', 'first_requested_utc' => '2026-12-20 13:00:00'), $now) === 3, 'Awaiting Teacher further out must be last');
$assert(Read::coordinationUrgency(array('awaiting_state' => 'needs_teacher', 'first_requested_utc' => '2026-12-01 13:00:00'), $now) === 0, 'A passed requested time is still urgent');

// Golden-hour badge: the policy is enabled for the day, but only the class interval that
// intersects a real window is eligible. Rates are basis points: 500 must display as 5%.
$goldenPolicy = array(
    'enabled' => true,
    'timezone' => 'Asia/Tehran',
    'rules' => array(array(
        'weekdays' => array(7), 'start' => '16:00', 'end' => '21:00',
        'bonus_basis_points' => 500, 'effective_from' => '2026-01-01 00:00:00',
    )),
);
$goldenEligible = Read::goldenHourLabel(GoldenHourRule::effectiveBonus($goldenPolicy, '2026-12-13 13:00:00'), '2026-12-13 13:00:00', '2026-12-13 13:30:00');
$goldenIneligible = Read::goldenHourLabel(GoldenHourRule::effectiveBonus($goldenPolicy, '2026-12-13 06:00:00'), '2026-12-13 06:00:00', '2026-12-13 06:30:00');
$assert($goldenEligible['key'] === 'yes' && str_contains($goldenEligible['label'], '5%'), 'An eligible class must show the real percentage (500 basis points = 5%)');
$assert(!str_contains($goldenEligible['label'], '500%'), 'The badge must never render basis points as a percentage');
$assert($goldenIneligible['key'] === 'no', 'A class outside the golden-hour window on the same UTC date must not be labelled golden');

// Expiry labels: the boundary is a whole instant, not a displayed date.
$assert(Read::expiryLabel('2026-12-13 13:00:00', $now) === 'Expires today', 'Under 24 hours must read as expiring today');
$assert(Read::expiryLabel('2026-12-19 12:00:00', $now) === '6 d left', 'Whole days must be shown');
$assert(Read::expiryLabel('2026-12-11 12:00:00', $now) === 'Expired 2 d ago', 'A passed window must say how long ago');
$assert(Read::expiryLabel('', $now) === 'No expiry recorded', 'A missing expiry must never be shown as zero days');
$assert(Read::remainingDays('2026-12-19 12:00:00', $now) === 6, 'Remaining days must be whole UTC days');
$assert(Read::remainingDays('2026-12-11 12:00:00', $now) === -2, 'A passed window must be negative');

// The five-week continuation rule is reused, never re-derived.
$ends = '2026-12-01 10:00:00';
$expiry = \Delnavazan\Platform\Core\Application\CanonicalContinuationRule::expiresAt($ends);
$assert(Read::continuationExpiry($ends) === $expiry, 'The read model must reuse the canonical continuation expiry');

// Delivery is confirmed only with delivery evidence. A hand-off is not delivery.
$confirmed = Read::notificationEvidence(array('rows' => array(
    array('event_key' => 'confirmed', 'category' => Status::DELIVERY_CONFIRMED, 'delivery_confirmed_at' => '2026-12-13 10:05:00'),
    array('event_key' => 'confirmed', 'category' => Status::HANDED_OFF, 'handed_off_at' => '2026-12-13 10:00:00'),
)), 'confirmed');
$assert($confirmed['confirmed'] === true && $confirmed['label'] === 'Delivered · confirmed by delivery evidence', 'Only delivery evidence may be labelled delivered');
$handed = Read::notificationEvidence(array('rows' => array(
    array('event_key' => 'confirmed', 'category' => Status::HANDED_OFF, 'handed_off_at' => '2026-12-13 10:00:00'),
)), 'confirmed');
$assert($handed['confirmed'] === false && str_contains($handed['label'], 'not confirmed'), 'A provider hand-off must never be promoted to delivery');
$missing = Read::notificationEvidence(array('available' => true), 'confirmed');
$assert($missing['key'] === 'missing' && $missing['confirmed'] === false, 'A valid empty source must report missing evidence, not unavailable');
$missingEvent = Read::notificationEvidence(array('available' => true, 'rows' => array(
    array('event_key' => 'cancelled', 'category' => Status::QUEUED),
)), 'confirmed');
$assert($missingEvent['key'] === 'missing', 'A different event must not become this event evidence');
$unavailable = Read::notificationEvidence(array('available' => false, 'rows' => array(
    array('event_key' => 'confirmed', 'category' => Status::DELIVERY_CONFIRMED, 'delivery_confirmed_at' => '2026-12-13 10:05:00'),
)), 'confirmed');
$assert($unavailable['key'] === 'unavailable' && $unavailable['confirmed'] === false && $unavailable['label'] === 'Evidence unavailable', 'An unavailable source must never reuse empty or delivered labels');
$assert(Read::reminderEvidence(array('available' => false), '2026-12-14 10:00:00', $now)['key'] === 'unavailable', 'An unavailable source must not be reported as due or not due');

// Reminder evidence: sent, due-unsent, not-due, past.
$reminderSent = Read::reminderEvidence(array('rows' => array(
    array('event_key' => 'intro_reminder', 'category' => Status::DELIVERY_CONFIRMED, 'delivery_confirmed_at' => '2026-12-13 09:00:00'),
)), '2026-12-14 10:00:00', $now);
$assert($reminderSent['key'] === Status::DELIVERY_CONFIRMED, 'A delivered reminder must keep its delivery evidence');
$assert(Read::reminderEvidence(array(), '2026-12-14 10:00:00', $now)['key'] === 'due_unsent', 'A reminder inside 24 hours without evidence is due-unsent');
$assert(Read::reminderEvidence(array(), '2026-12-20 10:00:00', $now)['key'] === 'not_due', 'A reminder outside 24 hours is not due');
$assert(Read::reminderEvidence(array(), '2026-12-12 10:00:00', $now)['key'] === 'past', 'A passed reminder window is past');

// Meet projection states are explicit, including a blocked projection and a missing room.
$assert(Read::meetState('', '', '')['key'] === 'none', 'No confirmation must not read as a Meet room');
$assert(Read::meetState('confirmed', 'ready', '')['label'] === 'Meet ready', 'A ready classroom is a ready Meet room');
$assert(Read::meetState('pending_projection', '', '')['label'] === 'Projection queued', 'A pending projection must be queued');
$assert(str_contains(Read::meetState('retryable', '', 'quota_exhausted')['label'], 'quota_exhausted'), 'A projection failure reason must be shown');
$assert(Read::meetState('cancelled', 'ready', '')['key'] === 'cancelled', 'A cancelled booking must never render a live Meet room');

// Money is shown in minor units with its recorded currency, never as a bare number.
$assert(Read::amountLabel(0, '') === 'No pending amount', 'A zero balance must say no pending amount');
$assert(Read::amountLabel(360000, 'AUD') === '3,600.00 AUD', 'A pending amount must keep its currency');

// Coordination sorting: urgency, then earliest requested time, then identity.
$rows = array(
    array('request_id' => 5, 'awaiting_state' => 'awaiting_teacher', 'first_requested_utc' => '2026-12-14 10:00:00', 'urgency_rank' => 3, 'student_name' => 'Later'),
    array('request_id' => 3, 'awaiting_state' => 'needs_teacher', 'first_requested_utc' => '2026-12-20 10:00:00', 'urgency_rank' => 1, 'student_name' => 'Needs'),
    array('request_id' => 4, 'awaiting_state' => 'needs_teacher', 'first_requested_utc' => '2026-12-14 10:00:00', 'urgency_rank' => 0, 'student_name' => 'Soon'),
    array('request_id' => 1, 'awaiting_state' => 'needs_teacher', 'first_requested_utc' => '', 'urgency_rank' => 1, 'student_name' => 'No time'),
);
$sorted = AcademyTableSort::sort($rows, 'urgency', 'asc', 'coordination');
$assert(array_column($sorted, 'request_id') === array(4, 1, 3, 5), 'Urgency sorting must be stable and put the imminent unassigned request first');
$sorted = AcademyTableSort::sort($rows, 'requested', 'asc', 'coordination');
$assert(array_column($sorted, 'request_id') === array(4, 5, 3, 1), 'Requested-time sorting must put the earliest time first and empty values last');

// A paid-but-unpaid replacement is never projected before payment; a pending/retryable one is.
$assert(AcademyIntroCommandService::replacementProjectionDecision('awaiting_payment') === 'await_payment', 'An awaiting-payment replacement must not be projected prematurely');
$assert(AcademyIntroCommandService::replacementProjectionDecision('pending_projection') === 'project', 'A pending projection must be attempted');
$assert(AcademyIntroCommandService::replacementProjectionDecision('retryable') === 'project', 'A retryable projection must be retried and reported');
$assert(AcademyIntroCommandService::replacementProjectionDecision('confirmed') === 'not_required', 'A already-confirmed replacement needs no second projection');

echo "Academy intro management unit passed\n";
