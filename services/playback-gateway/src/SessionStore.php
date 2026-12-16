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
        $tmp = $this->pendingFile($this->dir, json_encode($record, JSON_THROW_ON_ERROR));
        try {
            if (!@rename($tmp, $path)) throw new \RuntimeException('playback_session_store_unavailable');
            $tmp = '';
        } finally {
            if ($tmp !== '' && is_file($tmp)) @unlink($tmp);
        }
        return $id;
    }
    /**
     * Reject replay of the same signed grant jti. The marker keeps the grant expiry so
     * maintenance can remove it only after the grant itself can no longer validate.
     *
     * The complete marker is written to a private temporary file and published with an
     * exclusive hard link, so a concurrent sweep never observes a partial `.json` marker and
     * duplicate publishers still race on one atomic create.
     */
    public function recordJti(string $jti, int $expiresAt = 0): void {
        $dir = $this->jtiDirectory();
        $path = $dir . '/' . hash('sha256', $jti) . '.json';
        if (is_file($path)) throw new \RuntimeException('playback_grant_replayed');
        $tmp = $this->pendingFile($dir, json_encode(['created_at' => time(), 'expires_at' => max(0, $expiresAt)], JSON_THROW_ON_ERROR));
        try {
            if (!@link($tmp, $path)) {
                if (file_exists($path) || is_link($path)) throw new \RuntimeException('playback_grant_replayed');
                throw new \RuntimeException('playback_session_store_unavailable');
            }
        } finally {
            @unlink($tmp);
        }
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
        $handle = @opendir($this->dir);
        if (!is_resource($handle)) return 0;
        try {
            while (($entry = @readdir($handle)) !== false) {
                if (!str_ends_with($entry, '.json')) continue;
                $path = $this->dir . '/' . $entry;
                if (is_dir($path)) continue;
                $record = json_decode((string) @file_get_contents($path), true);
                if (is_array($record) && (int) ($record['expires_at'] ?? 0) > $now) $count++;
            }
        } finally {
            @closedir($handle);
        }
        return $count;
    }

    /** Remove at most sweep_limit expired or invalid tickets. */
    public function sweep(int $now = 0): void {
        $now = $now > 0 ? $now : time();
        $this->cleanupDirectory($this->dir, static function (string $path) use ($now): bool {
            $raw = @file_get_contents($path);
            if ($raw === false) return false;
            $record = json_decode($raw, true);
            if (is_array($record)) {
                $expires = self::timestampValue($record['expires_at'] ?? null);
                if ($expires !== null) return $expires <= $now;
            }
            $mtime = @filemtime($path);
            return is_int($mtime) && $mtime + GrantValidator::MAX_TTL + GrantValidator::CLOCK_SKEW <= $now;
        }, $now);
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
        $dir = $this->jtiDirectory(false);
        if ($dir === '') return;
        $this->cleanupDirectory($dir, function (string $path) use ($now): bool {
            $raw = @file_get_contents($path);
            if ($raw === false) return false;
            $record = json_decode($raw, true);
            $created = is_array($record) ? self::timestampValue($record['created_at'] ?? null) : null;
            $expiresPresent = is_array($record) && array_key_exists('expires_at', $record);
            $expires = $expiresPresent ? self::timestampValue($record['expires_at']) : null;
            if ($created !== null && $created > 0 && (!$expiresPresent || $expires !== null)) {
                if ($expiresPresent && $expires > 0) return $expires + GrantValidator::CLOCK_SKEW <= $now;
                return $created + GrantValidator::MAX_TTL + GrantValidator::CLOCK_SKEW <= $now;
            }
            // Malformed or partial metadata: retain conservatively at least the maximum grant
            // lifetime after the newest trusted timestamp (or the file mtime when none exists).
            $mtime = @filemtime($path);
            $mtime = is_int($mtime) ? $mtime : 0;
            $base = max($mtime, $created ?? 0);
            $keepUntil = $base > 0 ? $base + GrantValidator::MAX_TTL + GrantValidator::CLOCK_SKEW : PHP_INT_MAX;
            if ($expires !== null && $expires > 0) $keepUntil = max($keepUntil, $expires + GrantValidator::CLOCK_SKEW);
            return $keepUntil <= $now;
        }, $now);
    }

    /**
     * Visit at most sweep_scan_limit directory entries and unlink at most sweep_limit expired
     * files. Traversal resumes after a persisted cursor and wraps once, so live entries at the
     * beginning cannot starve expired entries later in the directory. No full-directory glob
     * array is materialised.
     */
    private function cleanupDirectory(string $dir, callable $expired, int $now): void {
        $handle = @opendir($dir);
        if (!is_resource($handle)) return;
        $cursorPath = $dir . '/.sweep-cursor';
        $cursorRaw = @file_get_contents($cursorPath);
        $cursor = is_string($cursorRaw) ? trim($cursorRaw) : '';
        if ($cursor !== '' && (str_contains($cursor, "\n") || in_array($cursor, array('.', '..', '.sweep-cursor'), true))) $cursor = '';
        $scanLimit = $this->scanLimit();
        $removeLimit = $this->limit();
        $scanned = 0;
        $removed = 0;
        $passed = $cursor === '';
        $wrapped = $cursor === '';
        $lastSurviving = $cursor;
        try {
            while ($removed < $removeLimit && $scanned < $scanLimit) {
                $entry = @readdir($handle);
                if ($entry === false) {
                    if (!$passed) {
                        rewinddir($handle);
                        $passed = true;
                        $wrapped = true;
                        continue;
                    }
                    if (!$wrapped) {
                        rewinddir($handle);
                        $wrapped = true;
                        continue;
                    }
                    break;
                }
                if (in_array($entry, array('.', '..', '.maintenance.lock', '.maintenance-at', '.sweep-cursor'), true)) continue;
                if (!$passed) {
                    if ($entry === $cursor) $passed = true;
                    continue;
                }
                $scanned++;
                $path = $dir . '/' . $entry;
                $removedNow = false;
                if (str_starts_with($entry, '.pending-') && str_ends_with($entry, '.tmp')) {
                    $mtime = @filemtime($path);
                    if (is_int($mtime) && $mtime + GrantValidator::MAX_TTL + GrantValidator::CLOCK_SKEW <= $now && @unlink($path)) {
                        $removed++;
                        $removedNow = true;
                    }
                } elseif (str_ends_with($entry, '.json') && !is_dir($path)) {
                    if ($expired($path) && @unlink($path)) {
                        $removed++;
                        $removedNow = true;
                    }
                }
                if (!$removedNow) $lastSurviving = $entry;
            }
        } finally {
            @closedir($handle);
        }
        if ($lastSurviving !== '' && $lastSurviving !== $cursor) {
            @file_put_contents($cursorPath, $lastSurviving, LOCK_EX);
            @chmod($cursorPath, 0600);
        }
    }

    private static function timestampValue(mixed $value): ?int {
        if (is_int($value) && $value >= 0) return $value;
        if (is_string($value) && preg_match('/^\d{1,12}$/D', $value) === 1) return (int) $value;
        if (is_float($value) && $value >= 0 && floor($value) === $value) return (int) $value;
        return null;
    }

    private function pendingFile(string $dir, string $json): string {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $tmp = $dir . '/.pending-' . bin2hex(random_bytes(12)) . '.tmp';
            $handle = @fopen($tmp, 'x');
            if (!is_resource($handle)) continue;
            $written = @fwrite($handle, $json);
            $flushed = @fflush($handle);
            if (function_exists('fsync')) @fsync($handle);
            fclose($handle);
            if ($written !== strlen($json) || !$flushed || !@chmod($tmp, 0600)) {
                @unlink($tmp);
                throw new \RuntimeException('playback_session_store_unavailable');
            }
            return $tmp;
        }
        throw new \RuntimeException('playback_session_store_unavailable');
    }

    private function jtiDirectory(bool $create = true): string {
        $dir = $this->dir . '/jti';
        if (!is_dir($dir)) {
            if (!$create) return '';
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) throw new \RuntimeException('playback_session_store_unavailable');
            @chmod($dir, 0700);
        }
        return $dir;
    }

    private function limit(): int {
        return min(5000, max(1, (int) $this->config->get('sweep_limit', 200)));
    }

    private function scanLimit(): int {
        $limit = $this->limit();
        return min(50000, max(1, (int) $this->config->get('sweep_scan_limit', max(100, $limit * 10))));
    }
}
