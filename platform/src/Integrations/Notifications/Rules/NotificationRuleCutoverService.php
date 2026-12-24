<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Core\Application\NotificationSupport;

require_once __DIR__ . '/../../../Core/Application/NotificationSupport.php';
require_once __DIR__ . '/NotificationEventRegistry.php';

/**
 * Per-event cutover between the legacy producers and the rule engine.
 *
 * Each catalogue event stays on its legacy producer until an administrator flips the event's flag
 * in the Notifications dashboard. While the engine owns an event its deliveries dispatch and the
 * legacy producer skips its send; while it does not, only the legacy path runs. The option is a
 * single audited map, so a migration is a configuration change, not a deployment — and the legacy
 * code remains as the tested rollback path.
 */
final class NotificationRuleCutoverService {
    private const OPTION = 'dzn_notification_rule_cutover';

    /** Events with a rule-engine publisher call site in the shipped source. */
    private const PUBLISHER_EVENTS = array(
        'booking.cancelled.teacher',
        'booking.confirmed.student',
        'booking.no_match.student',
        'booking.rescheduled.student',
        'enrolment.activated',
        'lesson.cancelled.student',
        'lesson.cancelled.teacher',
        'lesson.reminder.student',
        'payment.completed',
        'post_intro.invitation.student',
        'post_intro.survey.student',
        'renewal.guarantee_deadline_approaching.student',
        'renewal.manual_payment_required.student',
        'renewal.reminder_14d.student',
        'renewal.reminder_7d.student',
        'renewal.reminder_due.student',
        'renewal.term_lapsed.student',
    );

    /** Events whose legacy producer consults legacyGuard before sending. */
    private const LEGACY_GUARD_EVENTS = array(
        'attendance.absence_reported.admin',
        'attendance.absence_reported.teacher',
        'booking.cancelled.teacher',
        'booking.confirmed.student',
        'booking.intro_reminder.student',
        'booking.new.teacher',
        'booking.no_match.student',
        'booking.rescheduled.student',
        'booking.submitted.admin',
        'lesson.cancelled.student',
        'lesson.cancelled.teacher',
        'lesson.reminder.student',
        'post_intro.invitation.student',
        'post_intro.survey.student',
        'post_intro.term_payment.teacher',
        'renewal.guarantee_deadline_approaching.student',
        'renewal.manual_payment_required.student',
        'renewal.reminder_14d.student',
        'renewal.reminder_7d.student',
        'renewal.reminder_due.student',
        'renewal.term_lapsed.student',
    );

    /** @return string[] events with a rule-engine publisher call site. */
    public static function publisherEvents(): array {
        return self::PUBLISHER_EVENTS;
    }

    /** @return string[] events whose legacy producer checks legacyGuard. */
    public static function legacyGuardEvents(): array {
        return self::LEGACY_GUARD_EVENTS;
    }

    public static function hasPublisher(string $eventKey): bool {
        return in_array($eventKey, self::PUBLISHER_EVENTS, true);
    }

    public static function hasLegacyGuard(string $eventKey): bool {
        return in_array($eventKey, self::LEGACY_GUARD_EVENTS, true);
    }

    /**
     * Whether the rule engine currently owns dispatch for this event. Cutover is
     * effective only for an event with a publisher call site and at least one
     * active rule; legacy producers stay in control otherwise.
     */
    public static function engineOwns(string $eventKey): bool {
        if (!NotificationEventRegistry::has($eventKey)) return false;
        if (!self::hasPublisher($eventKey)) return false;
        $map = self::map();
        if (empty($map[$eventKey])) return false;
        return self::hasActiveRule($eventKey);
    }

    /** @return array<string,bool> the full cutover map. */
    public static function map(): array {
        return (array) get_option(self::OPTION, array());
    }

    /**
     * Flip one event's cutover with an audit trail. Enabling requires a
     * rule-engine publisher and at least one active rule; returning to legacy is
     * always allowed so a stale or mistaken flag can be cleared.
     *
     * @throws \RuntimeException on unknown event or unmet enable precondition.
     */
    public static function set(string $eventKey, bool $engineOwns, int $actor = 0, string $note = ''): void {
        if (!NotificationEventRegistry::has($eventKey)) throw new \RuntimeException('unknown_notification_event');
        $map = self::map();
        if (!empty($map[$eventKey]) === $engineOwns) return;
        if ($engineOwns) {
            if (!self::hasPublisher($eventKey)) throw new \RuntimeException('notification_event_publisher_missing');
            if (!self::hasActiveRule($eventKey)) throw new \RuntimeException('notification_rule_active_required');
        }
        $map[$eventKey] = $engineOwns;
        update_option(self::OPTION, $map, false);
        self::audit($eventKey, $engineOwns ? 'notification_rule_cutover.on' : 'notification_rule_cutover.off', $actor, $note);
    }

    private static function hasActiveRule(string $eventKey): bool {
        require_once __DIR__ . '/NotificationRuleRepository.php';
        try {
            return (new NotificationRuleRepository())->activeForEvent($eventKey) !== array();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Legacy producers call this before their own send; true means the engine already owns the event. */
    public static function legacyGuard(string $eventKey): bool {
        return self::engineOwns($eventKey);
    }

    private static function audit(string $eventKey, string $eventType, int $actor, string $note): void {
        try {
            global $wpdb;
            $table = $wpdb->prefix . 'dzn_platform_audit_events';
            $actorId = $actor > 0 ? $actor : NotificationSupport::actor();
            $wpdb->insert($table, array(
                'aggregate_type' => 'notification_rule_cutover',
                'aggregate_id' => $eventKey,
                'event_type' => $eventType,
                'actor_type' => $actorId > 0 ? 'administrator' : 'system',
                'actor_id' => $actorId,
                'reason_code' => 'cutover',
                'safe_detail' => mb_substr(trim($note), 0, 300),
                'idempotency_key' => hash_hmac('sha256', $eventType . ':' . $eventKey . ':' . time(), NotificationSupport::salt()),
                'occurred_at' => gmdate('Y-m-d H:i:s'),
            ));
        } catch (\Throwable) {
            // Cutover must not be blocked by an audit outage; the option itself is the record of truth.
        }
    }
}
