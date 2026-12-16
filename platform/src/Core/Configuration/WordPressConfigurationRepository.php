<?php
namespace Delnavazan\Platform\Core\Configuration;

/** WordPress/MariaDB storage for configuration values, drafts, immutable versions, command replay and audit. */
final class WordPressConfigurationRepository implements ConfigurationRepositoryInterface {
    private string $prefix;
    private ?array $activeCache = null;
    public function __construct() {
        global $wpdb;
        $this->prefix = $wpdb->prefix . 'dzn_configuration_';
    }
    public static function tables(): array {
        return array('values', 'versions', 'drafts', 'commands');
    }
    public function activeRows(): array {
        if ($this->activeCache !== null) return $this->activeCache;
        global $wpdb;
        $rows = $wpdb->get_results("SELECT config_key,value_json,version FROM {$this->prefix}values WHERE 1=1", ARRAY_A);
        $out = array();
        foreach ((array) $rows as $row) {
            $out[(string) $row['config_key']] = array('value' => json_decode((string) $row['value_json'], true), 'version' => (int) $row['version']);
        }
        return $this->activeCache = $out;
    }
    public function draft(string $id): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->prefix}drafts WHERE id=%s LIMIT 1", $id), ARRAY_A);
        if (!$row) return null;
        $row['id'] = (string) $row['id'];
        $row['owner_id'] = (int) $row['owner_id'];
        $row['base_versions'] = json_decode((string) $row['base_versions_json'], true) ?: array();
        $row['changes'] = json_decode((string) $row['changes_json'], true) ?: array();
        return $row;
    }
    public function ownerDraft(int $ownerId): ?array {
        global $wpdb;
        $id = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->prefix}drafts WHERE owner_id=%d AND status='draft' ORDER BY updated_at_utc DESC LIMIT 1", $ownerId));
        return $id === null ? null : $this->draft((string) $id);
    }
    public function saveDraft(string $id, int $ownerId, array $baseVersions, array $changes, string $reason, string $status, string $now): void {
        global $wpdb;
        $existing = $this->draft($id);
        $data = array('owner_id' => $ownerId, 'base_versions_json' => wp_json_encode($baseVersions), 'changes_json' => wp_json_encode($changes), 'reason' => mb_substr($reason, 0, 500), 'status' => $status, 'updated_at_utc' => $now);
        if ($existing) {
            $ok = $wpdb->update($this->prefix . 'drafts', $data, array('id' => $id));
        } else {
            $data['id'] = $id;
            $data['created_at_utc'] = $now;
            $ok = $wpdb->insert($this->prefix . 'drafts', $data);
        }
        if ($ok === false) throw new \RuntimeException('configuration_draft_persistence_failed');
    }
    public function transaction(callable $callback) {
        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('configuration_transaction_failed');
        try {
            $result = $callback();
            if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('configuration_commit_failed');
            $this->activeCache = null;
            return $result;
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            $this->activeCache = null;
            throw $error;
        }
    }
    public function lockKeys(array $keys): array {
        global $wpdb;
        $out = array();
        foreach ($keys as $key) {
            $value = $wpdb->get_var($wpdb->prepare("SELECT version FROM {$this->prefix}values WHERE config_key=%s FOR UPDATE", $key));
            $out[(string) $key] = $value === null ? 0 : (int) $value;
        }
        return $out;
    }
    public function writeValues(int $actorId, string $batchId, string $reason, string $now, array $values, bool $force = false): array {
        global $wpdb;
        $catalogue = ConfigurationCatalogue::all();
        $locked = $this->lockKeys(array_keys($values));
        $written = array();
        foreach ($values as $key => $value) {
            $current = $locked[$key] ?? 0;
            $existing = $current > 0 ? $wpdb->get_var($wpdb->prepare("SELECT value_json FROM {$this->prefix}values WHERE config_key=%s FOR UPDATE", $key)) : null;
            $previous = $existing === null ? null : json_decode((string) $existing, true);
            if (!$force && $current > 0 && $previous === $value) {
                $written[$key] = array('previous' => $previous, 'value' => $value, 'version' => $current, 'previous_version' => $current, 'changed' => false);
                continue;
            }
            $encoded = wp_json_encode($value);
            $version = $current + 1;
            $insert = $wpdb->insert($this->prefix . 'versions', array(
                'config_key' => $key, 'version' => $version,
                'previous_json' => $current > 0 ? wp_json_encode($previous) : null,
                'new_json' => $encoded, 'batch_id' => $batchId, 'reason' => mb_substr($reason, 0, 500),
                'status' => 'published', 'effective_at_utc' => $now, 'modified_at_utc' => $now, 'published_at_utc' => $now,
                'actor_id' => $actorId, 'idempotency_key' => $batchId . ':' . $key,
            ));
            if ($insert === false) throw new \RuntimeException('configuration_version_persistence_failed');
            if ($current > 0) {
                $ok = $wpdb->update($this->prefix . 'values', array('value_json' => $encoded, 'version' => $version, 'updated_at_utc' => $now, 'updated_by' => $actorId, 'batch_id' => $batchId), array('config_key' => $key));
            } else {
                $ok = $wpdb->insert($this->prefix . 'values', array('config_key' => $key, 'value_json' => $encoded, 'version' => $version, 'updated_at_utc' => $now, 'updated_by' => $actorId, 'batch_id' => $batchId));
            }
            if ($ok === false) throw new \RuntimeException('configuration_value_persistence_failed');
            $written[$key] = array('previous' => $previous, 'value' => $value, 'version' => $version, 'previous_version' => $current, 'changed' => true);
            $meta = $catalogue[$key] ?? array();
            if (!empty($meta['sensitive'])) {
                $this->audit('configuration.sensitive_published', (string) $key, $actorId, $batchId, $reason, $now);
            }
        }
        $this->activeCache = null;
        return $written;
    }
    public function command(string $idempotencyKey): ?array {
        global $wpdb;
        $row = $wpdb->get_var($wpdb->prepare("SELECT result_json FROM {$this->prefix}commands WHERE idempotency_key=%s LIMIT 1", $idempotencyKey));
        return $row === null ? null : (json_decode((string) $row, true) ?: array());
    }
    public function saveCommand(string $idempotencyKey, string $operation, int $actorId, array $result, string $now, ?string $batchId): void {
        global $wpdb;
        $ok = $wpdb->insert($this->prefix . 'commands', array('idempotency_key' => $idempotencyKey, 'operation' => $operation, 'actor_id' => $actorId, 'result_json' => wp_json_encode($result), 'created_at_utc' => $now, 'batch_id' => $batchId));
        if ($ok === false) {
            $existing = $this->command($idempotencyKey);
            if ($existing === null) throw new \RuntimeException('configuration_command_persistence_failed');
        }
    }
    public function history(string $key, int $limit = 100): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->prefix}versions WHERE config_key=%s ORDER BY version DESC LIMIT %d", $key, max(1, min(500, $limit))), ARRAY_A);
        $out = array();
        foreach ((array) $rows as $row) {
            $out[] = array(
                'id' => (int) $row['id'], 'config_key' => (string) $row['config_key'], 'version' => (int) $row['version'],
                'previous' => $row['previous_json'] === null ? null : json_decode((string) $row['previous_json'], true),
                'value' => json_decode((string) $row['new_json'], true), 'batch_id' => (string) $row['batch_id'], 'reason' => (string) $row['reason'],
                'status' => (string) $row['status'], 'effective_at_utc' => (string) $row['effective_at_utc'],
                'modified_at_utc' => (string) $row['modified_at_utc'], 'published_at_utc' => (string) $row['published_at_utc'],
                'actor_id' => (int) $row['actor_id'],
            );
        }
        return $out;
    }
    public function version(string $key, int $version): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->prefix}versions WHERE config_key=%s AND version=%d LIMIT 1", $key, $version), ARRAY_A);
        if (!$row) return null;
        return array('config_key' => $key, 'version' => (int) $row['version'], 'value' => json_decode((string) $row['new_json'], true));
    }
    public function audit(string $event, string $key, int $actorId, ?string $batchId, string $reason, string $now): void {
        global $wpdb;
        $id = abs((int) crc32($key));
        $detail = mb_strimwidth((string) wp_json_encode(array('key' => $key, 'batch' => $batchId, 'reason' => mb_substr($reason, 0, 300))), 0, 1500, '');
        $idem = hash('sha256', implode('|', array('configuration', $event, $key, (string) $batchId, $reason, $now)));
        $ok = $wpdb->insert($wpdb->prefix . 'dzn_platform_audit_events', array(
            'aggregate_type' => 'configuration', 'aggregate_id' => $id, 'event_type' => substr($event, 0, 64),
            'actor_type' => $actorId > 0 ? 'user' : 'system', 'actor_id' => $actorId > 0 ? $actorId : null,
            'reason_code' => 'configuration_change', 'safe_detail' => $detail, 'idempotency_key' => $idem, 'occurred_at' => $now,
        ));
        if ($ok === false) throw new \RuntimeException('configuration_audit_persistence_failed');
    }
}
