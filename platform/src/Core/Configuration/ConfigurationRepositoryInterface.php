<?php
namespace Delnavazan\Platform\Core\Configuration;

/**
 * Storage boundary for the versioned configuration centre.
 * The WordPress implementation uses the plugin tables; tests may use an in-memory repository.
 */
interface ConfigurationRepositoryInterface {
    /** @return array<string,array{value:mixed,version:int}> */
    public function activeRows(): array;
    public function draft(string $id): ?array;
    public function ownerDraft(int $ownerId): ?array;
    public function saveDraft(string $id, int $ownerId, array $baseVersions, array $changes, string $reason, string $status, string $now): void;
    public function transaction(callable $callback);
    /** @return array<string,int> current version per key */
    public function lockKeys(array $keys): array;
    /** @param array<string,mixed> $values @return array<string,array{previous:mixed,value:mixed,version:int,previous_version:int}> */
    public function writeValues(int $actorId, string $batchId, string $reason, string $now, array $values, bool $force = false): array;
    public function command(string $idempotencyKey): ?array;
    public function saveCommand(string $idempotencyKey, string $operation, int $actorId, array $result, string $now, ?string $batchId): void;
    /** @return list<array<string,mixed>> */
    public function history(string $key, int $limit = 100): array;
    public function version(string $key, int $version): ?array;
    public function audit(string $event, string $key, int $actorId, ?string $batchId, string $reason, string $now): void;
}
