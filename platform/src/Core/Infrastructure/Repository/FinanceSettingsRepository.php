<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/**
 * Versioned, append-only configuration storage for presentation and finance defaults.
 *
 * These settings never rewrite a completed transaction, statement or lesson snapshot.
 *
 * Immutability control (2026-12): a recorded version is never updated and never deleted. A change
 * appends a new version and the previous version keeps its recorded value; its effective interval is
 * closed by the successor's own `effective_from` when history is resolved. The only in-place write
 * this repository permits is {@see supersede()}, which flips an active version's lifecycle marker so
 * the next version can take the single active slot — it never touches the recorded value, key,
 * type or version number.
 *
 * Tamper evidence: every version's `platform_audit_events` row carries a `chain=<digest>;prev=<n>`
 * prefix whose digest binds the stored value, the version identity and the predecessor's digest.
 * {@see verifyHistory()} recomputes that chain, so an in-place edit, a reordering or a deletion of an
 * interior version breaks verification. The chain has no secret: it detects silent edits, and it
 * cannot stop an actor who holds raw database write access from rewriting the whole chain.
 */
final class FinanceSettingsRepository {
    public const CHAIN_GENESIS = 'genesis';

    private string $prefix;
    public function __construct() { global $wpdb; $this->prefix = $wpdb->prefix . 'dzn_'; }

    public function begin(): void { global $wpdb; if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || $wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('Finance settings transaction start failed'); }
    public function commit(): void { global $wpdb; if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('Finance settings transaction commit failed'); }
    public function rollback(): void { global $wpdb; $wpdb->query('ROLLBACK'); }

    public function active(string $key, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->prefix}finance_settings WHERE setting_key=%s AND active_slot=1 AND status='active'" . ($lock ? ' FOR UPDATE' : ''), $key));
    }

    /** @return list<object> */
    public function history(string $key): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->prefix}finance_settings WHERE setting_key=%s ORDER BY setting_version DESC,id DESC", $key)) ?: array();
    }

    public function byId(int $id, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->prefix}finance_settings WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id));
    }

    /**
     * Append one new version row. There is deliberately no update or delete counterpart: a value is
     * corrected by appending a later version, and history is closed by its successor, not rewritten.
     */
    public function insert(array $data): int {
        global $wpdb;
        if ($wpdb->insert($this->prefix . 'finance_settings', $data) === false) throw new \RuntimeException('Finance setting persistence failed: ' . $wpdb->last_error);
        return (int) $wpdb->insert_id;
    }

    /**
     * Close the active version's interval by handing the single active slot to its successor.
     *
     * This is the one permitted in-place transition: it writes only the lifecycle marker and the
     * closure metadata, is a compare-and-swap against the active state, and can never be reversed.
     */
    public function supersede(int $id, string $now, int $actor): void {
        global $wpdb;
        $changed = $wpdb->update(
            $this->prefix . 'finance_settings',
            array('status' => 'superseded', 'active_slot' => null, 'updated_at' => $now, 'updated_by' => $actor),
            array('id' => $id, 'active_slot' => 1, 'status' => 'active')
        );
        if ($changed !== 1) throw new \RuntimeException('Finance setting supersession lost its compare-and-swap');
    }

    public function nextVersion(string $key): int {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(setting_version),0)+1 FROM {$this->prefix}finance_settings WHERE setting_key=%s", $key));
    }

    /**
     * Record the evidence event for one stored version, chained to the version it follows.
     *
     * The previous and new values remain available in the versioned setting history; the safe detail
     * here is a short, bounded summary. The chain digest is the tamper-evidence product, so the detail
     * budget is reduced to leave room for it.
     */
    public function audit(int $settingId, string $settingKey, string $eventType, int $actor, string $now, ?string $safeDetail = null): void {
        global $wpdb;
        $row = $this->byId($settingId);
        if ($row === null || (string) $row->setting_key !== $settingKey) throw new \RuntimeException('Finance setting audit requires a stored version');
        // Chain to the nearest recorded predecessor; a key whose history predates this control re-anchors.
        $previous = $this->previousVersion($settingKey, (int) $row->setting_version);
        $previousVersion = $previous === null ? 0 : (int) $previous->setting_version;
        $previousChain = $previous === null ? null : $this->recordedChain((int) $previous->id);
        $previousDigest = $previousChain === null ? self::CHAIN_GENESIS : $previousChain['digest'];
        $digest = $this->versionDigest($row, $previousDigest);
        $detail = 'chain=' . $digest . ';prev=' . $previousVersion . ($safeDetail === null ? '' : ';' . substr($safeDetail, 0, 108));
        $inserted = $wpdb->insert($this->prefix . 'platform_audit_events', array(
            'aggregate_type' => 'finance_settings',
            'aggregate_id' => $settingId,
            'event_type' => substr($eventType, 0, 64),
            'actor_type' => 'user',
            'actor_id' => $actor,
            'reason_code' => null,
            'safe_detail' => $detail,
            'idempotency_key' => hash('sha256', 'finance_settings:' . $settingKey . ':' . $eventType . ':' . $settingId . ':' . $now),
            'occurred_at' => $now,
        ));
        if ($inserted === false) throw new \RuntimeException('Finance setting audit evidence could not be recorded');
    }

    /** The chained digest of one stored version: its recorded facts plus its predecessor's digest. */
    public function versionDigest(object $row, string $previousDigest): string {
        return hash('sha256', implode('|', array(
            $previousDigest,
            (string) $row->setting_key,
            (string) $row->setting_type,
            (string) $row->setting_version,
            hash('sha256', (string) $row->setting_value),
            (string) $row->created_at,
            (string) $row->created_by,
        )));
    }

    /**
     * Recompute one key's evidence chain in recorded version order.
     *
     * A version whose evidence row carries no chain marker was recorded before this control and
     * re-anchors the chain, so historical keys verify without a false break.
     *
     * @return array{ok:bool,versions:int,chained:int,legacy:int,head:?string,broken_version:?int}
     */
    public function verifyHistory(string $key): array {
        $rows = array_reverse($this->history($key));
        $previousDigest = self::CHAIN_GENESIS;
        $chained = 0;
        $legacy = 0;
        $head = null;
        $broken = null;
        $expectedPreviousVersion = 0;
        foreach ($rows as $row) {
            $version = (int) $row->setting_version;
            $recorded = $this->recordedChain((int) $row->id);
            if ($recorded === null) {
                $legacy++;
                $previousDigest = self::CHAIN_GENESIS;
                $expectedPreviousVersion = $version;
                continue;
            }
            if ($recorded['previous'] !== $expectedPreviousVersion || !hash_equals($this->versionDigest($row, $previousDigest), $recorded['digest'])) {
                $broken = $version;
                break;
            }
            $previousDigest = $recorded['digest'];
            $expectedPreviousVersion = $version;
            $head = $recorded['digest'];
            $chained++;
        }
        return array('ok' => $broken === null, 'versions' => count($rows), 'chained' => $chained, 'legacy' => $legacy, 'head' => $head, 'broken_version' => $broken);
    }

    /**
     * Chained evidence rows whose stored version row no longer exists.
     *
     * A deleted version leaves its evidence behind, so this catches the removal a chain walk alone
     * cannot see — the last version of a key. The evidence table has no secret either: an actor who
     * deletes both the version and its evidence row defeats this check, which is why the audit table
     * stays insert-only by workflow and why deletion is no longer reachable from application code.
     *
     * @return list<int>
     */
    public function orphanedEvidence(): array {
        global $wpdb;
        $ids = $wpdb->get_col(
            "SELECT evidence.aggregate_id FROM {$this->prefix}platform_audit_events evidence LEFT JOIN {$this->prefix}finance_settings setting_row ON setting_row.id=evidence.aggregate_id WHERE evidence.aggregate_type='finance_settings' AND evidence.safe_detail LIKE 'chain=%' AND setting_row.id IS NULL ORDER BY evidence.aggregate_id"
        ) ?: array();
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** The recorded chain digest and predecessor version of one stored version, if it has one. */
    private function recordedChain(int $settingId): ?array {
        global $wpdb;
        $detail = $wpdb->get_var($wpdb->prepare(
            "SELECT safe_detail FROM {$this->prefix}platform_audit_events WHERE aggregate_type='finance_settings' AND aggregate_id=%d AND safe_detail LIKE %s ORDER BY id ASC LIMIT 1",
            $settingId,
            'chain=%'
        ));
        if (!is_string($detail) || preg_match('/^chain=([0-9a-f]{64});prev=(\d+)/', $detail, $matches) !== 1) return null;
        return array('digest' => $matches[1], 'previous' => (int) $matches[2]);
    }

    /** The nearest recorded version that precedes one version of the same key. */
    private function previousVersion(string $key, int $version): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->prefix}finance_settings WHERE setting_key=%s AND setting_version<%d ORDER BY setting_version DESC LIMIT 1", $key, $version));
    }
}
