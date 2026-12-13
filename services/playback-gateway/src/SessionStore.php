<?php
declare(strict_types=1);

namespace Delnavazan\Gateway;

/** Short-lived, one-grant stream ticket. The raw playback grant never appears in a URL. */
final class SessionStore {
    private string $dir;
    public function __construct(private Config $config) {
        $this->dir = rtrim((string) $config->get('runtime_dir'), '/') . '/sessions';
        if (!is_dir($this->dir) && !mkdir($this->dir, 0700, true) && !is_dir($this->dir)) throw new \RuntimeException('playback_session_store_unavailable');
        chmod($this->dir, 0700);
    }
    public function create(array $payload): string {
        $id = bin2hex(random_bytes(24));
        $record = ['payload' => $payload, 'expires_at' => time() + (int) $this->config->get('ticket_ttl_seconds')];
        $path = $this->dir . '/' . $id . '.json';
        if (@file_put_contents($path, json_encode($record, JSON_THROW_ON_ERROR), LOCK_EX) === false) throw new \RuntimeException('playback_session_store_unavailable');
        chmod($path, 0600);
        return $id;
    }
    /**
     * Reject replay of the same signed grant jti. The marker keeps the grant expiry so
     * maintenance can remove it only after the grant itself can no longer validate.
     */
    public function recordJti(string $jti, int $expiresAt = 0): void {
        $dir = $this->dir . '/jti';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new \RuntimeException('playback_session_store_unavailable');
        $path = $dir . '/' . hash('sha256', $jti) . '.json';
        $handle = @fopen($path, 'x');
        if (!is_resource($handle)) throw new \RuntimeException('playback_grant_replayed');
        fwrite($handle, json_encode(['created_at' => time(), 'expires_at' => max(0, $expiresAt)], JSON_THROW_ON_ERROR));
        fclose($handle);
        chmod($path, 0600);
    }

    public function get(string $id, ?int $now = null): array {
        if (preg_match('/^[a-f0-9]{48}$/D', $id) !== 1) throw new \RuntimeException('playback_ticket_invalid');
        $now ??= time();
        $path = $this->dir . '/' . $id . '.json';
        if (!is_file($path)) throw new \RuntimeException('playback_ticket_invalid');
        $record = json_decode((string) @file_get_contents($path), true);
        if (!is_array($record) || (int) ($record['expires_at'] ?? 0) <= $now || !is_array($record['payload'] ?? null)) {
            @unlink($path);
            throw new \RuntimeException('playback_ticket_expired');
        }
        return $record['payload'];
    }
    public function activeCount(?int $now = null): int {
        $now ??= time();
        $count = 0;
        foreach (@glob($this->dir . '/*.json') ?: [] as $path) {
            $record = json_decode((string) @file_get_contents($path), true);
            if (is_array($record) && (int) ($record['expires_at'] ?? 0) > $now) $count++;
        }
        return $count;
    }

    /** Remove at most sweep_limit expired or invalid tickets. */
    public function sweep(int $now = 0): void {
        $now = $now > 0 ? $now : time();
        $limit = $this->limit();
        $removed = 0;
        foreach (@glob($this->dir . '/*.json') ?: [] as $path) {
            if ($removed >= $limit) break;
            $record = json_decode((string) @file_get_contents($path), true);
            if (!is_array($record) || (int) ($record['expires_at'] ?? 0) <= $now) {
                if (@unlink($path)) $removed++;
            }
        }
    }

    /**
     * Opportunistic, concurrency-safe maintenance for a per-request PHP process. It is
     * throttled and bounded so no request can scan or delete an unbounded directory.
     */
    public function maintenance(int $now = 0, bool $force = false): void {
        $now = $now > 0 ? $now : time();
        $lock = @fopen($this->dir . '/.maintenance.lock', 'c');
        if (!is_resource($lock)) return;
        try {
            if (!@flock($lock, LOCK_EX | LOCK_NB)) return;
            $marker = $this->dir . '/.maintenance-at';
            $interval = max(5, (int) $this->config->get('maintenance_interval_seconds', 60));
            if (!$force && is_file($marker) && $now - (int) @filemtime($marker) < $interval) return;
            @file_put_contents($marker, (string) $now);
            @chmod($marker, 0600);
            $this->sweep($now);
            $this->pruneJti($now);
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
            @chmod($this->dir . '/.maintenance.lock', 0600);
        }
    }

    /** Replay markers may only be removed once the grant expiry plus clock skew has passed. */
    private function pruneJti(int $now): void {
        $dir = $this->dir . '/jti';
        if (!is_dir($dir)) return;
        $limit = $this->limit();
        $removed = 0;
        foreach (@glob($dir . '/*.json') ?: [] as $path) {
            if ($removed >= $limit) break;
            $record = json_decode((string) @file_get_contents($path), true);
            if (!is_array($record)) {
                if (@unlink($path)) $removed++;
                continue;
            }
            $expiresAt = (int) ($record['expires_at'] ?? 0);
            $removeAfter = $expiresAt > 0
                ? $expiresAt + GrantValidator::CLOCK_SKEW
                : (int) ($record['created_at'] ?? 0) + GrantValidator::MAX_TTL + GrantValidator::CLOCK_SKEW;
            if ($removeAfter <= $now && @unlink($path)) $removed++;
        }
    }

    private function limit(): int {
        return min(5000, max(1, (int) $this->config->get('sweep_limit', 200)));
    }
}
