<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

/**
 * Persistence boundary for notification rule definitions and their immutable versions.
 *
 * A definition row owns identity (uid, reference code, event key, name, category) and its current
 * lifecycle state. Every configuration change writes a new immutable version row and points the
 * definition at it; rollback re-points the definition at an older version. Nothing here is ever
 * rewritten in place, and no version row is deleted, so history is complete and auditable.
 */
final class NotificationRuleRepository {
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

    public function definition(int $id, bool $lock = false): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_definitions WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id);
    }
    public function definitionByUid(string $uid, bool $lock = false): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_definitions WHERE uid=%s" . ($lock ? ' FOR UPDATE' : ''), $uid);
    }
    public function definitionByReference(string $reference, bool $lock = false): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_definitions WHERE reference_code=%s" . ($lock ? ' FOR UPDATE' : ''), $reference);
    }
    /** @return object[] all definitions, newest first. */
    public function definitions(): array {
        global $wpdb;
        return $wpdb->get_results("SELECT * FROM {$this->p}notification_rule_definitions ORDER BY id DESC") ?: array();
    }
    /** @return object[] definitions for one event key, newest first. */
    public function definitionsForEvent(string $eventKey): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}notification_rule_definitions WHERE event_key=%s ORDER BY id DESC", $eventKey)) ?: array();
    }
    /** @return object[] active definitions for one event key. */
    public function activeForEvent(string $eventKey): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}notification_rule_definitions WHERE event_key=%s AND state='active' ORDER BY id", $eventKey)) ?: array();
    }
    /** @return object[] all active definitions. */
    public function activeDefinitions(): array {
        global $wpdb;
        return $wpdb->get_results("SELECT * FROM {$this->p}notification_rule_definitions WHERE state='active' ORDER BY id") ?: array();
    }
    public function insertDefinition(array $data): int {
        return $this->insert('notification_rule_definitions', $data, 'Notification rule persistence failed');
    }
    public function updateDefinition(int $id, int $expectedVersion, array $fields, string $now, int $actor): void {
        global $wpdb;
        $fields['rule_version'] = $expectedVersion + 1;
        $fields['updated_at'] = $now;
        $fields['updated_by'] = $actor;
        $changed = $wpdb->update($this->p . 'notification_rule_definitions', $fields, array('id' => $id, 'rule_version' => $expectedVersion));
        if ($changed !== 1) throw new \RuntimeException('stale_notification_rule');
    }

    public function version(int $id, bool $lock = false): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_versions WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id);
    }
    public function versionByUid(string $uid, bool $lock = false): ?object {
        return $this->one("SELECT * FROM {$this->p}notification_rule_versions WHERE uid=%s" . ($lock ? ' FOR UPDATE' : ''), $uid);
    }
    /** @return object[] all versions of one rule, newest first. */
    public function versionsFor(int $ruleId): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}notification_rule_versions WHERE rule_id=%d ORDER BY version_number DESC", $ruleId)) ?: array();
    }
    public function nextVersionNumber(int $ruleId): int {
        global $wpdb;
        return 1 + (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(version_number),0) FROM {$this->p}notification_rule_versions WHERE rule_id=%d", $ruleId));
    }
    public function insertVersion(array $data): int {
        return $this->insert('notification_rule_versions', $data, 'Notification rule version persistence failed');
    }
    /** A version is only retired, never rewritten. @return bool true when the guard transition applied. */
    public function retireVersion(int $id): bool {
        global $wpdb;
        $changed = $wpdb->update($this->p . 'notification_rule_versions', array('state' => 'retired'), array('id' => $id, 'state' => 'active'));
        return $changed === 1;
    }
    /** A version is only superseded, never rewritten. */
    public function supersedeVersion(int $id): bool {
        global $wpdb;
        $changed = $wpdb->update($this->p . 'notification_rule_versions', array('state' => 'superseded'), array('id' => $id, 'state' => 'active'));
        return $changed === 1;
    }

    public function duplicate(\Throwable $e): ?string {
        if (!preg_match("/Duplicate entry .* for key ['`](?:[^'`.]+\\.)?([^'`]+)['`]/i", $e->getMessage(), $m)) return null;
        $key = strtolower((string) $m[1]);
        return in_array($key, array('uid', 'reference_code', 'rule_version'), true) ? $key : null;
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
