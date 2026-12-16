<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

require_once __DIR__ . '/NotificationRuleDispatchWorker.php';
require_once __DIR__ . '/NotificationRuleEventPublisher.php';
require_once __DIR__ . '/NotificationRuleEngine.php';

/**
 * Registration point for the rule engine's runtime seams:
 *  - the two-minute dispatch cron,
 *  - the booking-confirmed publisher bridge (first cutover candidate),
 *  - a generic `dzn_notification_rule_publish` action any domain service can fire.
 *
 * The payload for the generic action is `{event, subject_kind, subject_id, facts, idempotency_key}`;
 * unknown events are dropped by the publisher, so a stray publish is always safe.
 */
final class NotificationRuleBootstrap {
    public static function register(): void {
        NotificationRuleDispatchWorker::register();

        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['dzn_two_minutes'] ??= array('interval' => 120, 'display' => 'Delnavazan every two minutes');
            return $schedules;
        });

        if (!wp_next_scheduled(NotificationRuleDispatchWorker::HOOK)) {
            wp_schedule_event(time() + NotificationRuleDispatchWorker::INTERVAL, 'dzn_two_minutes', NotificationRuleDispatchWorker::HOOK);
        }

        // Booking confirmation: publish the canonical student confirmation event for rule processing.
        add_action('dzn_booking_confirmed', function (int $studentId, int $bookingId, array $facts = array()): void {
            $payload = array_merge((array) $facts, array('student_id' => $studentId, 'booking_id' => $bookingId));
            NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', $bookingId, $payload, 'booking_confirmed:' . $bookingId);
        }, 10, 3);

        // Generic publishing bridge for every other call site.
        add_action('dzn_notification_rule_publish', function (string $eventKey, array $payload, string $idempotencyKey): void {
            $subjectKind = (string) ($payload['subject_kind'] ?? '');
            $subjectId = (int) ($payload['subject_id'] ?? 0);
            NotificationRuleEventPublisher::dispatch($eventKey, $subjectKind, $subjectId, $payload, $idempotencyKey, false);
        }, 10, 3);

        require_once __DIR__ . '/NotificationRulePublisherListeners.php';
        NotificationRulePublisherListeners::register();
    }
}
