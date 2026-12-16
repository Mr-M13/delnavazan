<?php
namespace Delnavazan\Platform\Core\Configuration;

/** Unified draft → validation → preview → publish → audit service for eligible operational configuration. */
final class ConfigurationService {
    public const VIEW_CAPABILITY = 'dzn_view_configuration';
    public const MANAGE_CAPABILITY = 'dzn_manage_configuration';
    public const PUBLISH_CAPABILITY = 'dzn_publish_configuration';

    private ConfigurationRepositoryInterface $repository;
    private $logoValidator;
    private $clock;
    /** @var array<string,array{value:mixed,version:int}>|null */
    private ?array $rowsCache = null;

    public function __construct(ConfigurationRepositoryInterface $repository, ?callable $logoValidator = null, ?callable $clock = null) {
        $this->repository = $repository;
        $this->logoValidator = $logoValidator;
        $this->clock = $clock;
    }
    private function now(): string {
        return $this->clock ? (string) ($this->clock)() : gmdate('Y-m-d H:i:s');
    }
    /** @return array<string,array{value:mixed,version:int}> */
    private function rows(): array {
        if ($this->rowsCache === null) $this->rowsCache = $this->repository->activeRows();
        return $this->rowsCache;
    }
    private function resetRowsCache(): void { $this->rowsCache = null; }
    public function catalogue(): array { return ConfigurationCatalogue::all(); }
    public function sections(): array { return ConfigurationCatalogue::sections(); }
    public function current(string $key) {
        $defs = ConfigurationCatalogue::all();
        if (!isset($defs[$key])) throw new \InvalidArgumentException('configuration_key_unknown');
        $rows = $this->rows();
        return array_key_exists($key, $rows) ? $rows[$key]['value'] : $defs[$key]['default'];
    }
    public function currentWithVersion(string $key): array {
        $rows = $this->rows();
        $defs = ConfigurationCatalogue::all();
        if (!isset($defs[$key])) throw new \InvalidArgumentException('configuration_key_unknown');
        return array('value' => array_key_exists($key, $rows) ? $rows[$key]['value'] : $defs[$key]['default'], 'version' => $rows[$key]['version'] ?? 0);
    }
    public function allActive(): array {
        $out = array();
        foreach (ConfigurationCatalogue::all() as $key => $def) $out[$key] = $def['default'];
        foreach ($this->rows() as $key => $row) if (isset($out[$key])) $out[$key] = $row['value'];
        return $out;
    }
    public function activeVersions(): array {
        $out = array();
        foreach ($this->rows() as $key => $row) $out[$key] = $row['version'];
        return $out;
    }
    public function search(string $query = '', string $section = ''): array {
        $query = trim(mb_strtolower($query));
        $out = array();
        foreach (ConfigurationCatalogue::all() as $key => $def) {
            if ($section !== '' && $def['section'] !== $section) continue;
            if ($query !== '') {
                $haystack = mb_strtolower(implode(' ', array($key, $def['label_en'], $def['label_fa'], $def['description_en'], $def['description_fa'], (string) ($def['search_terms'] ?? ''), (string) ($def['managed_by'] ?? ''))));
                if (!str_contains($haystack, $query)) continue;
            }
            $out[$key] = $def;
        }
        return $out;
    }
    public function validateValues(array $values): array {
        $clean = array();
        $catalogue = ConfigurationCatalogue::all();
        if (count($values) === 0) throw new \InvalidArgumentException('configuration_changes_required');
        foreach ($values as $key => $value) {
            $key = (string) $key;
            if (!isset($catalogue[$key])) throw new \InvalidArgumentException('configuration_key_unknown');
            $def = $catalogue[$key];
            if (!empty($def['managed_by'])) throw new \InvalidArgumentException('managed_by_external_authority');
            if (empty($def['editable'])) throw new \InvalidArgumentException('configuration_key_read_only');
            $checked = ConfigurationValidator::validate($key, $value);
            if (!$checked['ok']) throw new \InvalidArgumentException((string) ($checked['errors'][0] ?? 'configuration_invalid'));
            $normalised = $checked['value'];
            if ($key === 'appearance.logo_attachment_id' && (int) $normalised > 0 && $this->logoValidator && !($this->logoValidator)((int) $normalised)) {
                throw new \InvalidArgumentException('invalid_logo_attachment');
            }
            $clean[$key] = $normalised;
        }
        return $clean;
    }
    public function sensitiveKeys(array $values): array {
        $out = array();
        foreach (array_keys($values) as $key) {
            $def = ConfigurationCatalogue::all()[(string) $key] ?? null;
            if ($def && (!empty($def['sensitive']) || !empty($def['requires_confirmation']))) $out[] = (string) $key;
        }
        return $out;
    }
    public function saveDraft(?string $draftId, int $ownerId, array $values, string $reason = ''): array {
        $clean = $this->validateValues($values);
        $reason = trim($reason);
        if (mb_strlen($reason) > 500) throw new \InvalidArgumentException('reason_too_long');
        $existing = $draftId ? $this->repository->draft($draftId) : null;
        if ($existing && ((int) $existing['owner_id'] !== $ownerId || $existing['status'] !== 'draft')) throw new \InvalidArgumentException('draft_unavailable');
        if ($existing) {
            $base = (array) $existing['base_versions'];
            $changes = (array) $existing['changes'];
            $versions = $this->activeVersions();
            foreach ($clean as $key => $value) {
                if (!array_key_exists($key, $base)) $base[$key] = (int) ($versions[$key] ?? 0);
                $changes[$key] = $value;
            }
            $id = $draftId;
        } else {
            $id = bin2hex(random_bytes(16));
            $base = array();
            $versions = $this->activeVersions();
            foreach ($clean as $key => $value) $base[$key] = (int) ($versions[$key] ?? 0);
            $changes = $clean;
        }
        $this->repository->saveDraft((string) $id, $ownerId, $base, $changes, $reason, 'draft', $this->now());
        return $this->repository->draft((string) $id) ?? array();
    }
    public function discardDraft(string $draftId, int $ownerId): void {
        $draft = $this->repository->draft($draftId);
        if (!$draft || (int) $draft['owner_id'] !== $ownerId || $draft['status'] !== 'draft') throw new \InvalidArgumentException('draft_unavailable');
        $this->repository->saveDraft($draftId, (int) $draft['owner_id'], (array) $draft['base_versions'], (array) $draft['changes'], (string) $draft['reason'], 'discarded', $this->now());
    }
    public function draftForOwner(int $ownerId): ?array {
        return $this->repository->ownerDraft($ownerId);
    }
    public function previewDraft(array $draft): array {
        $active = $this->allActive();
        $rows = array();
        $sensitive = array();
        foreach ((array) ($draft['changes'] ?? array()) as $key => $value) {
            $key = (string) $key;
            $def = ConfigurationCatalogue::all()[$key] ?? null;
            if (!$def) continue;
            $rows[] = array('key' => $key, 'label_en' => $def['label_en'], 'label_fa' => $def['label_fa'], 'old' => $active[$key] ?? null, 'new' => $value, 'changed' => ($active[$key] ?? null) !== $value, 'sensitive' => !empty($def['sensitive']) || !empty($def['requires_confirmation']));
            if (!empty($def['sensitive']) || !empty($def['requires_confirmation'])) $sensitive[] = $key;
        }
        return array('draft_id' => $draft['id'] ?? '', 'base_versions' => $draft['base_versions'] ?? array(), 'reason' => $draft['reason'] ?? '', 'rows' => $rows, 'sensitive_keys' => $sensitive, 'requires_confirmation' => count($sensitive) > 0, 'proposed' => array_replace($active, (array) ($draft['changes'] ?? array())), 'valid' => true);
    }
    public function previewValues(array $values): array {
        $clean = $this->validateValues($values);
        return $this->previewDraft(array('id' => '', 'changes' => $clean, 'base_versions' => array(), 'reason' => ''));
    }
    private function payloadDigest(array $values, array $extra = array()): string {
        $canonical = $values;
        ksort($canonical);
        $payload = array('values' => $canonical, 'extra' => $extra);
        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    public function publishDraft(string $draftId, int $actorId, string $reason, string $idempotencyKey = '', bool $confirmedSensitive = false): array {
        return $this->repository->transaction(function () use ($draftId, $actorId, $reason, $idempotencyKey, $confirmedSensitive) {
            $draft = $this->repository->draft($draftId);
            if (!$draft) throw new \InvalidArgumentException('draft_unavailable');
            if ((int) $draft['owner_id'] !== $actorId) throw new \InvalidArgumentException('draft_unavailable');
            $clean = $this->validateValues((array) $draft['changes']);
            $key = $this->normaliseIdempotency('publish_draft', $actorId, $idempotencyKey, $this->payloadDigest($clean, array('draft_id' => $draftId)));
            $prior = $this->repository->command($key);
            if ($prior !== null) return $prior;
            if ($draft['status'] !== 'draft') throw new \InvalidArgumentException('draft_unavailable');
            $reason = trim($reason) !== '' ? trim($reason) : (string) $draft['reason'];
            $result = $this->publishWithinTransaction($clean, (array) $draft['base_versions'], $actorId, $reason, $key, $confirmedSensitive, 'draft', $draftId, false, true);
            $this->repository->saveDraft($draftId, (int) $draft['owner_id'], (array) $draft['base_versions'], (array) $draft['changes'], $reason, 'published', $this->now());
            $this->repository->saveCommand($key, 'publish_draft', $actorId, $result, $this->now(), $result['batch_id']);
            $this->resetRowsCache();
            return $result;
        });
    }
    public function publish(array $values, int $actorId, string $reason, string $idempotencyKey = '', bool $confirmedSensitive = false, array $expectedVersions = []): array {
        return $this->publishInternal($values, $actorId, $reason, $idempotencyKey, $confirmedSensitive, $expectedVersions, 'publish', false);
    }
    private function publishInternal(array $values, int $actorId, string $reason, string $idempotencyKey, bool $confirmedSensitive, array $expectedVersions, string $operation, bool $force): array {
        $result = $this->repository->transaction(function () use ($values, $actorId, $reason, $idempotencyKey, $confirmedSensitive, $expectedVersions, $operation, $force) {
            $clean = $this->validateValues($values);
            $key = $this->normaliseIdempotency($operation, $actorId, $idempotencyKey, $this->payloadDigest($clean));
            $prior = $this->repository->command($key);
            if ($prior !== null) return $prior;
            $source = $operation === 'restore' ? 'restore' : 'direct';
            $published = $this->publishWithinTransaction($clean, $expectedVersions, $actorId, trim($reason), $key, $confirmedSensitive, $source, null, $force, true);
            $this->repository->saveCommand($key, $operation, $actorId, $published, $this->now(), $published['batch_id']);
            return $published;
        });
        $this->resetRowsCache();
        return $result;
    }
    private function publishWithinTransaction(array $values, array $expectedVersions, int $actorId, string $reason, string $commandKey, bool $confirmedSensitive, string $source, ?string $draftId, bool $force = false, bool $validated = false): array {
        $clean = $validated ? $values : $this->validateValues($values);
        if (trim($reason) === '') throw new \InvalidArgumentException('publish_reason_required');
        if (mb_strlen($reason) > 500) throw new \InvalidArgumentException('reason_too_long');
        $versions = $this->repository->lockKeys(array_keys($clean));
        foreach ($expectedVersions as $key => $expected) {
            $key = (string) $key;
            if (!array_key_exists($key, $clean)) continue;
            if ((int) $expected !== (int) ($versions[$key] ?? 0)) throw new \RuntimeException('stale_configuration_version');
        }
        $sensitive = $this->sensitiveKeys($clean);
        if (count($sensitive) > 0 && !$confirmedSensitive) throw new \InvalidArgumentException('sensitive_confirmation_required');
        $now = $this->now();
        $batch = bin2hex(random_bytes(16));
        $written = $this->repository->writeValues($actorId, $batch, $reason, $now, $clean, $force);
        $this->rowsCache = null;
        $result = array('batch_id' => $batch, 'published_at_utc' => $now, 'effective_at_utc' => $now, 'actor_id' => $actorId, 'reason' => $reason, 'source' => $source, 'draft_id' => $draftId, 'idempotency_key' => $commandKey, 'rows' => $written, 'sensitive_keys' => $sensitive, 'saved' => count(array_filter($written, static fn($row) => !empty($row['changed']))));
        foreach (array_keys($clean) as $key) $this->repository->audit('configuration.published', $key, $actorId, $batch, $reason, $now);
        return $result;
    }
    public function resolveRestore(string $key, ?int $version): array {
        $def = ConfigurationCatalogue::all()[$key] ?? null;
        if (!$def) throw new \InvalidArgumentException('configuration_key_unknown');
        if (!empty($def['managed_by'])) throw new \InvalidArgumentException('managed_by_external_authority');
        if (empty($def['editable'])) throw new \InvalidArgumentException('configuration_key_read_only');
        if ($version === null) {
            $value = $def['default'];
        } else {
            $row = $this->repository->version($key, $version);
            if (!$row) throw new \InvalidArgumentException('configuration_version_not_found');
            $value = $row['value'];
        }
        $current = $this->currentWithVersion($key);
        return array('key' => $key, 'version' => $version, 'value' => $value, 'current' => $current['value'], 'current_version' => $current['version']);
    }
    public function restore(string $key, ?int $version, int $actorId, string $reason, string $idempotencyKey = '', bool $confirmedSensitive = false): array {
        $resolved = $this->resolveRestore($key, $version);
        $result = $this->publishInternal(array($key => $resolved['value']), $actorId, $reason, $idempotencyKey, $confirmedSensitive, array($key => $resolved['current_version']), 'restore', true);
        $result['restored_to_version'] = $version;
        return $result;
    }
    public function history(string $key, int $limit = 100): array {
        if (!isset(ConfigurationCatalogue::all()[$key])) throw new \InvalidArgumentException('configuration_key_unknown');
        return $this->repository->history($key, $limit);
    }
    public function validateDraftFreshness(array $draft): bool {
        $versions = $this->activeVersions();
        foreach ((array) ($draft['base_versions'] ?? array()) as $key => $base) {
            if ((int) $base !== (int) ($versions[$key] ?? 0)) return false;
        }
        return true;
    }
    private function normaliseIdempotency(string $operation, int $actorId, string $key, string $payloadDigest): string {
        $key = trim($key);
        if ($key === '') return bin2hex(random_bytes(32));
        return hash('sha256', implode('|', array('configuration', $operation, (string) $actorId, $key, $payloadDigest)));
    }
}
