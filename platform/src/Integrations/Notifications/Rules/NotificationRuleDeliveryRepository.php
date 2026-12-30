<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

/**
 * Persistence boundary for the rule engine's delivery aggregate: inbound events (the outbox), pending
 * deliveries, attempts and the delivery/suppression log.
 *
 * The aggregate row is the delivery: every mutation of a delivery (claim, hand-off, retry, suppression,
 * cancellation) happens inside a transaction that locks the delivery row first. The event outbox row is
 * the idempotent receipt of one published domain event — its unique key is the only duplicate arbiter.
 */
final class NotificationRuleDeliveryRepository {
    public const EVENT_STATES = array('pending', 'processed', 'closed');
    public const DELIVERY_STATES = array('scheduled', 'queued', 'dispatching', 'dispatched', 'delivered', 'suppressed', 'cancelled', 'expired', 'failed', 'closed');
    public const ATTEMPT_STATES = array('leased', 'handed_off', 'acknowledged', 'failed', 'expired', 'abandoned');

    private string $p;
    public function __construct() {
        global $wpdb;
        $this->p = $wpdb->prefix . 'dzn_';
    }
    public function begin(): void {
        global $wpdb;
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || $wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('Transaction start failed');
        }
    }
    public function commit(): void {
        global $wpdb;
        if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('Transaction commit failed');
    }
    public function rollback(): void {
        global $wpdb;
        $wpdb->query('ROLLBACK');
    }

    /* ---- inbound events (outbox) ---- */

    public function event(int $id, bool $lock = false): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_events WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id);
    }
    public function eventByKey(string $idempotencyKey): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_events WHERE idempotency_key=%s", $idempotencyKey);
    }
    public function insertEvent(array $data): int {
        return $this->insert('notification_rule_events', $data, 'Notification rule event persistence failed');
    }
    /** @return object[] the oldest pending events, bounded. */
    public function pendingEvents(int $limit = 50): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}notification_rule_events WHERE state='pending' ORDER BY id LIMIT %d", max(1, $limit))) ?: array();
    }
    public function markEventProcessed(int $id, string $now): void {
        global $wpdb;
        $changed = $wpdb->update($this->p . 'notification_rule_events', array('state' => 'processed', 'processed_at' => $now), array('id' => $id, 'state' => 'pending'));
        if ($changed !== 1) throw new \RuntimeException('stale_notification_rule_event');
    }
    public function closeEvent(int $id): void {
        global $wpdb;
        $changed = $wpdb->update($this->p . 'notification_rule_events', array('state' => 'closed'), array('id' => $id, 'state' => 'pending'));
        if ($changed !== 1) throw new \RuntimeException('stale_notification_rule_event');
    }

    /* ---- deliveries ---- */

    public function delivery(int $id, bool $lock = false): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_deliveries WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id);
    }
    public function deliveryByKey(string $idempotencyKey): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_deliveries WHERE idempotency_key=%s", $idempotencyKey);
    }
    public function insertDelivery(array $data): int {
        return $this->insert('notification_rule_deliveries', $data, 'Notification rule delivery persistence failed');
    }
    /** @return object[] open deliveries due now, oldest first. */
    public function dueDeliveries(string $now, int $limit = 25): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}notification_rule_deliveries WHERE state IN ('scheduled','queued') AND scheduled_for <= %s ORDER BY scheduled_for LIMIT %d",
            $now, max(1, $limit)
        )) ?: array();
    }
    /** @return object[] deliveries of one event awaiting delivery (the reconciliation candidates). */
    public function pendingForSubject(string $eventKey, string $recipientKind, int $recipientId): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}notification_rule_deliveries WHERE event_key=%s AND recipient_kind=%s AND recipient_id=%d AND state IN ('scheduled','queued')",
            $eventKey, $recipientKind, $recipientId
        )) ?: array();
    }
    /** @return object[] every open delivery for a recipient, any event (cross-event reconciliation). */
    public function pendingForRecipient(string $recipientKind, int $recipientId): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}notification_rule_deliveries WHERE recipient_kind=%s AND recipient_id=%d AND state IN ('scheduled','queued')",
            $recipientKind, $recipientId
        )) ?: array();
    }
    /** @return object[] all open deliveries whose reference field may have changed with this subject. */
    public function pendingReferenceDeliveries(string $eventKey, string $recipientKind, int $recipientId): array {
        return $this->pendingForSubject($eventKey, $recipientKind, $recipientId);
    }
    /** @return object[] open deliveries of one rule (deactivation candidates). */
    public function pendingForRule(int $ruleId, int $limit = 1000): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}notification_rule_deliveries WHERE rule_id=%d AND state IN ('scheduled','queued') ORDER BY id LIMIT %d",
            $ruleId, max(1, $limit)
        )) ?: array();
    }
    /** @return object[] recent deliveries of one rule, newest first. */
    public function deliveriesForRule(int $ruleId, int $limit = 100): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}notification_rule_deliveries WHERE rule_id=%d ORDER BY id DESC LIMIT %d", $ruleId, max(1, $limit))) ?: array();
    }
    /** @return object[] recent deliveries, newest first. */
    public function recentDeliveries(int $limit = 100): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}notification_rule_deliveries ORDER BY id DESC LIMIT %d", max(1, $limit))) ?: array();
    }
    /** @return object[] recent delivery/suppression log rows, newest first. */
    public function recentLogs(int $limit = 200): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}notification_rule_logs ORDER BY id DESC LIMIT %d", max(1, $limit))) ?: array();
    }
    /** @return object[] recent inbound events, newest first. */
    public function recentEvents(int $limit = 100): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}notification_rule_events ORDER BY id DESC LIMIT %d", max(1, $limit))) ?: array();
    }
    public function updateDeliveryState(int $id, int $expectedVersion, string $state, array $fields, string $now): void {
        global $wpdb;
        $fields['state'] = $state;
        $fields['delivery_version'] = $expectedVersion + 1;
        $fields['updated_at'] = $now;
        $changed = $wpdb->update($this->p . 'notification_rule_deliveries', $fields, array('id' => $id, 'delivery_version' => $expectedVersion));
        if ($changed !== 1) throw new \RuntimeException('stale_notification_rule_delivery');
    }
    public function updateDelivery(int $id, array $fields): void {
        global $wpdb;
        $changed = $wpdb->update($this->p . 'notification_rule_deliveries', $fields, array('id' => $id));
        if ($changed !== 1) throw new \RuntimeException('stale_notification_rule_delivery');
    }

    /* ---- attempts ---- */

    public function attempt(int $deliveryId, int $sequence, string $channel): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_attempts WHERE delivery_id=%d AND attempt_sequence=%d AND channel=%s", $deliveryId, $sequence, $channel);
    }
    /** @return object[] complete durable attempt history for one delivery; fails closed on read error */
    public function attemptsForDelivery(int $deliveryId, bool $lock = false): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}notification_rule_attempts WHERE delivery_id=%d ORDER BY attempt_sequence ASC, channel ASC, id ASC" . ($lock ? ' FOR UPDATE' : ''),
            $deliveryId
        ));
        if (!is_array($rows) || (string) $wpdb->last_error !== '') {
            throw new \RuntimeException('notification_rule_attempt_history_unreadable');
        }
        return $rows;
    }
    public function insertAttempt(array $data): int {
        return $this->insert('notification_rule_attempts', $data, 'Notification rule attempt persistence failed');
    }
    public function finishAttempt(int $id, string $state, array $fields): void {
        global $wpdb;
        $fields['state'] = $state;
        $changed = $wpdb->update($this->p . 'notification_rule_attempts', $fields, array('id' => $id));
        if ($changed !== 1) throw new \RuntimeException('stale_notification_rule_attempt');
    }

    /* ---- log ---- */

    public function insertLog(array $data): int {
        return $this->insert('notification_rule_logs', $data, 'Notification rule log persistence failed');
    }

    public function duplicate(\Throwable $e): ?string {
        if (!preg_match("/Duplicate entry .* for key ['`](?:[^'`.]+\\.)?([^'`]+)['`]/i", $e->getMessage(), $m)) return null;
        $key = strtolower((string) $m[1]);
        return in_array($key, array('uid', 'idempotency_key', 'delivery_sequence'), true) ? $key : null;
    }

    private function one(string $sql, ...$args): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare($sql, ...$args));
    }
    private function insert(string $table, array $data, string $message): int {
        global $wpdb;
        $old = $wpdb->suppress_errors(true);
        $ok = $wpdb->insert($this->p . $table, $data);
        $error = $wpdb->last_error;
        $wpdb->suppress_errors($old);
        if ($ok === false) throw new \RuntimeException($message . ': ' . $error);
        return (int) $wpdb->insert_id;
    }
}
