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

    /** Whether the rule engine currently owns dispatch for this event. */
    public static function engineOwns(string $eventKey): bool {
        if (!NotificationEventRegistry::has($eventKey)) return false;
        $map = (array) get_option(self::OPTION, array());
        return !empty($map[$eventKey]);
    }

    /** @return array<string,bool> the full cutover map. */
    public static function map(): array {
        return (array) get_option(self::OPTION, array());
    }

    /** Flip one event's cutover with an audit trail. @throws \RuntimeException on unknown event. */
    public static function set(string $eventKey, bool $engineOwns, int $actor = 0, string $note = ''): void {
        if (!NotificationEventRegistry::has($eventKey)) throw new \RuntimeException('unknown_notification_event');
        $map = self::map();
        if (!empty($map[$eventKey]) === $engineOwns) return;
        $map[$eventKey] = $engineOwns;
        update_option(self::OPTION, $map, false);
        self::audit($eventKey, $engineOwns ? 'notification_rule_cutover.on' : 'notification_rule_cutover.off', $actor, $note);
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
