<?php
declare(strict_types=1);

namespace Delnavazan\Gateway;

/** Short-lived, one-grant stream ticket. The raw playback grant never appears in a URL. */
final class SessionStore {
    private string $runtimeDir;
    private string $dir;
    public function __construct(private Config $config) {
        $this->runtimeDir = rtrim((string) $config->get('runtime_dir'), '/');
        $this->dir = $this->runtimeDir . '/sessions';
        if (!is_dir($this->dir) && !mkdir($this->dir, 0700, true) && !is_dir($this->dir)) throw new \RuntimeException('playback_session_store_unavailable');
        chmod($this->dir, 0700);
    }
    public function create(array $payload): string {
        $id = bin2hex(random_bytes(24));
        $basename = $id . '.json';
        $expiresAt = time() + (int) $this->config->get('ticket_ttl_seconds');
        $grantExpires = (int) ($payload['exp'] ?? 0);
        if ($grantExpires > 0) $expiresAt = min($expiresAt, $grantExpires);
        $record = ['payload' => $payload, 'expires_at' => $expiresAt];
        $path = $this->dir . '/' . $basename;
        $tmp = $this->pendingFile($this->dir, json_encode($record, JSON_THROW_ON_ERROR), 'tickets');
        $published = false;
        try {
            if (!@rename($tmp, $path)) throw new \RuntimeException('playback_session_store_unavailable');
            $tmp = '';
            $published = true;
            $this->enqueueCleanupEntry('tickets', $basename);
        } catch (\Throwable $e) {
            if ($published && is_file($path)) @unlink($path);
            throw $e;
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
        $basename = hash('sha256', $jti) . '.json';
        $path = $dir . '/' . $basename;
        if (is_file($path) || is_file($this->legacyDir('jti') . '/' . $basename)) throw new \RuntimeException('playback_grant_replayed');
        $tmp = $this->pendingFile($dir, json_encode(['created_at' => time(), 'expires_at' => max(0, $expiresAt)], JSON_THROW_ON_ERROR), 'jti');
        $published = false;
        try {
            if (!@link($tmp, $path)) {
                if (file_exists($path) || is_link($path)) throw new \RuntimeException('playback_grant_replayed');
                throw new \RuntimeException('playback_session_store_unavailable');
            }
            $published = true;
            $this->enqueueCleanupEntry('jti', $basename);
        } catch (\Throwable $e) {
            if ($published && is_file($path)) @unlink($path);
            throw $e;
        } finally {
            @unlink($tmp);
        }
    }

    public function get(string $id, ?int $now = null): array {
        if (preg_match('/^[a-f0-9]{48}$/D', $id) !== 1) throw new \RuntimeException('playback_ticket_invalid');
        $now ??= time();
        $basename = $id . '.json';
        $path = $this->dir . '/' . $basename;
        if (!is_file($path) && is_file($this->legacyDir('tickets') . '/' . $basename)) $path = $this->legacyDir('tickets') . '/' . $basename;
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
        foreach (array($this->dir, $this->legacyDir('tickets')) as $dir) {
            if (!is_dir($dir)) continue;
            try {
                foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $file) {
                    $entry = $file->getFilename();
                    if (!str_ends_with($entry, '.json')) continue;
                    $path = $dir . '/' . $entry;
                    if (is_dir($path)) continue;
                    $record = json_decode((string) @file_get_contents($path), true);
                    if (is_array($record) && (int) ($record['expires_at'] ?? 0) > $now) $count++;
                }
            } catch (\Throwable) {
                continue;
            }
        }
        return $count;
    }

    /** Remove at most sweep_limit expired or invalid tickets. */
    public function sweep(int $now = 0): void {
        $now = $now > 0 ? $now : time();
        $this->cleanupQueue('tickets', $this->dir, static function (string $path) use ($now): bool {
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

    /** Opportunistic, concurrency-safe maintenance for a per-request PHP process. */
    public function maintenance(int $now = 0, bool $force = false): void {
        $now = $now > 0 ? $now : time();
        $lock = @fopen($this->runtimeDir . '/.maintenance.lock', 'c');
        if (!is_resource($lock)) return;
        try {
            if (!@flock($lock, LOCK_EX | LOCK_NB)) return;
            $marker = $this->runtimeDir . '/.maintenance-at';
            $interval = max(5, (int) $this->config->get('maintenance_interval_seconds', 60));
            if (!$force && is_file($marker) && $now - (int) @filemtime($marker) < $interval) return;
            @file_put_contents($marker, (string) $now);
            @chmod($marker, 0600);
            $this->sweep($now);
            $this->pruneJti($now);
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
            @chmod($this->runtimeDir . '/.maintenance.lock', 0600);
        }
    }

    /** Replay markers may only be removed once the grant expiry plus clock skew has passed. */
    private function pruneJti(int $now): void {
        $dir = $this->jtiDirectory(false);
        if ($dir === '') return;
        $this->cleanupQueue('jti', $dir, function (string $path) use ($now): bool {
            $raw = @file_get_contents($path);
            if ($raw === false) return false;
            $record = json_decode($raw, true);
            $created = is_array($record) ? self::timestampValue($record['created_at'] ?? null) : null;
            $expiresPresent = is_array($record) && array_key_exists('expires_at', $record);
            $expires = $expiresPresent ? self::timestampValue($record['expires_at']) : null;
            $validCreated = $created !== null && $created > 0 && $created <= $now + GrantValidator::CLOCK_SKEW;
            $validExpires = !$expiresPresent || ($expires !== null && ($expires === 0 || ($validCreated && $expires > $created)));
            if ($validCreated && $validExpires) {
                if ($expiresPresent && $expires > 0) return $expires + GrantValidator::CLOCK_SKEW <= $now;
                return $created + GrantValidator::MAX_TTL + GrantValidator::CLOCK_SKEW <= $now;
            }
            // Malformed or inconsistent metadata: retain conservatively at least the maximum
            // grant lifetime after the newest trusted timestamp (or the file mtime when none exists).
            $mtime = @filemtime($path);
            $mtime = is_int($mtime) ? $mtime : 0;
            $base = max($mtime, $created ?? 0);
            $keepUntil = $base > 0 ? $base + GrantValidator::MAX_TTL + GrantValidator::CLOCK_SKEW : PHP_INT_MAX;
            if ($expires !== null && $expires > 0) $keepUntil = max($keepUntil, $expires + GrantValidator::CLOCK_SKEW);
            return $keepUntil <= $now;
        }, $now);
    }

    /**
     * Bounded cleanup over the append-only category log. The resume offset is a byte offset
     * read with fseek(), so late or invalid cursor values cost O(1) and never walk directory
     * entries. Each pass reads at most sweep_scan_limit log lines, requeues live entries into
     * the alternate log, and swaps logs only at end-of-file. Legacy flat directories are rotated
     * once into a migration directory whose head is processed and removed in bounded batches.
     */
    private function cleanupQueue(string $category, string $dir, callable $expired, int $now): void {
        $lock = @fopen($this->lockPath($category), 'c');
        if (!is_resource($lock)) return;
        @chmod($this->lockPath($category), 0600);
        try {
            if (!@flock($lock, LOCK_EX)) return;
            $state = $this->readState($category);
            $migrationMarker = $this->migrationMarkerPath($category);
            if (!is_file($migrationMarker)) {
                $legacy = $this->legacyDir($category);
                if (!is_dir($legacy) && is_dir($dir)) {
                    $heldJti = null;
                    $subJti = $dir . '/jti';
                    if ($category === 'tickets' && is_dir($subJti)) {
                        $candidate = $this->runtimeDir . '/.jti-preserve-' . bin2hex(random_bytes(6));
                        if (@rename($subJti, $candidate)) $heldJti = $candidate;
                    }
                    if (@rename($dir, $legacy)) {
                        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) return;
                        @chmod($dir, 0700);
                    }
                    if ($heldJti !== null) @rename($heldJti, $subJti);
                }
                if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return;
                @chmod($dir, 0700);
            }
            if ($state === null) {
                $state = ['active' => 'a', 'offset' => 0];
                if (!$this->writeState($category, $state)) return;
            }
            $removed = 0;
            $removeLimit = $this->limit();
            $legacy = $this->legacyDir($category);
            if (is_dir($legacy)) {
                $this->migrateLegacy($category, $legacy, $dir, $state, $expired, $now, $removed, $removeLimit);
            }
            if (is_dir($legacy)) @rmdir($legacy);
            if (!is_dir($legacy) && !is_file($migrationMarker)) {
                $written = @file_put_contents($migrationMarker, '1', LOCK_EX);
                if ($written === false || $written !== 1 || !@chmod($migrationMarker, 0600)) {
                    // Keep an empty legacy sentinel so the next pass retries the marker write
                    // instead of rotating the live session directory again.
                    @mkdir($legacy, 0700, true);
                    @chmod($legacy, 0700);
                    return;
                }
                @chmod($migrationMarker, 0600);
            }
            if ($removed >= $removeLimit) return;
            $active = $state['active'];
            $other = $active === 'a' ? 'b' : 'a';
            $activePath = $this->logPath($category, $active);
            $otherPath = $this->logPath($category, $other);
            $activeSize = is_file($activePath) ? @filesize($activePath) : 0;
            $otherSize = is_file($otherPath) ? @filesize($otherPath) : 0;
            if ((!is_int($activeSize) || $activeSize === 0) && is_int($otherSize) && $otherSize > 0) {
                if (!$this->writeState($category, ['active' => $other, 'offset' => 0])) return;
                @unlink($activePath);
                $state = ['active' => $other, 'offset' => 0];
                $active = $other;
                $other = $active === 'a' ? 'b' : 'a';
                $activePath = $this->logPath($category, $active);
                $otherPath = $this->logPath($category, $other);
            }
            if (!is_file($activePath)) {
                @file_put_contents($activePath, '');
                @chmod($activePath, 0600);
            }
            if (!is_file($otherPath)) {
                @file_put_contents($otherPath, '');
                @chmod($otherPath, 0600);
            }
            $handle = @fopen($activePath, 'c+');
            $nextHandle = @fopen($otherPath, 'c+b');
            if (!is_resource($handle) || !is_resource($nextHandle)) {
                if (is_resource($handle)) fclose($handle);
                if (is_resource($nextHandle)) fclose($nextHandle);
                return;
            }
            if (@fseek($nextHandle, 0, SEEK_END) !== 0) {
                fclose($handle);
                fclose($nextHandle);
                return;
            }
            $nextSize = @ftell($nextHandle);
            if (!is_int($nextSize)) {
                fclose($handle);
                fclose($nextHandle);
                return;
            }
            $size = @filesize($activePath);
            $size = is_int($size) ? $size : 0;
            $offset = (int) $state['offset'];
            if ($offset < 0 || $offset > $size) $offset = 0;
            fseek($handle, $offset);
            $scanLimit = $this->scanLimit();
            $scanned = 0;
            $eof = false;
            $writeOk = true;
            $committedOffset = $offset;
            while ($scanned < $scanLimit && $removed < $removeLimit) {
                $line = fgets($handle);
                if ($line === false) {
                    $eof = true;
                    break;
                }
                $scanned++;
                $entry = trim($line);
                if ($entry !== '' && $entry === basename($entry) && preg_match('/^[A-Za-z0-9._-]+$/D', $entry) === 1) {
                    $path = $dir . '/' . $entry;
                    if (is_file($path)) {
                        $removedNow = false;
                        if (str_starts_with($entry, '.pending-') && str_ends_with($entry, '.tmp')) {
                            $mtime = @filemtime($path);
                            if (is_int($mtime) && $mtime + GrantValidator::MAX_TTL + GrantValidator::CLOCK_SKEW <= $now && @unlink($path)) {
                                $removed++;
                                $removedNow = true;
                            }
                        } elseif (str_ends_with($entry, '.json')) {
                            if ($expired($path) && @unlink($path)) {
                                $removed++;
                                $removedNow = true;
                            }
                        }
                        if (is_file($path)) {
                            $lineOut = $entry . "\n";
                            $writer = $this->config->get('cleanup_log_writer');
                            $written = is_callable($writer) ? $writer($nextHandle, $lineOut) : @fwrite($nextHandle, $lineOut);
                            if (!is_int($written) || $written !== strlen($lineOut)) {
                                @ftruncate($nextHandle, $nextSize);
                                @fseek($nextHandle, $nextSize, SEEK_SET);
                                $writeOk = false;
                                break;
                            }
                            $nextSize += $written;
                        }
                    }
                }
                $pos = ftell($handle);
                if ($pos !== false) $committedOffset = $pos;
            }
            $flushOk = @fflush($nextHandle);
            fclose($handle);
            fclose($nextHandle);
            @chmod($otherPath, 0600);
            if (!$flushOk) return;
            if ($eof && $writeOk) {
                if ($this->writeState($category, ['active' => $other, 'offset' => 0])) {
                    if (!@unlink($activePath)) @file_put_contents($activePath, '');
                }
            } else {
                $this->writeState($category, ['active' => $active, 'offset' => $committedOffset]);
            }
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Move/delete at most sweep_scan_limit entries from the head of a legacy flat directory,
     * sharing the caller's sweep_limit removal budget and queueing live entries into the
     * inactive log. Processed entries leave the directory, so repeated passes progress.
     */
    private function migrateLegacy(string $category, string $legacyDir, string $currentDir, array &$state, callable $expired, int $now, int &$removed, int $removeLimit): void {
        foreach (array('.maintenance.lock', '.maintenance-at', '.sweep-cursor') as $retired) {
            @unlink($legacyDir . '/' . $retired);
        }
        $scanLimit = $this->scanLimit();
        $iterator = $this->directoryIterator($legacyDir);
        $scanned = 0;
        $otherSlot = $state['active'] === 'a' ? 'b' : 'a';
        while ($scanned < $scanLimit && $removed < $removeLimit && $iterator->valid()) {
            $current = $iterator->current();
            $entry = $current instanceof \SplFileInfo ? $current->getFilename() : basename((string) $iterator->key());
            $iterator->next();
            if ($entry === '.' || $entry === '..') continue;
            $scanned++;
            $legacyPath = $legacyDir . '/' . $entry;
            $currentPath = $currentDir . '/' . $entry;
            if (in_array($entry, array('.maintenance.lock', '.maintenance-at', '.sweep-cursor'), true)) {
                @unlink($legacyPath);
                continue;
            }
            if ($entry !== basename($entry) || preg_match('/^[A-Za-z0-9._-]+$/D', $entry) !== 1) {
                @unlink($legacyPath);
                continue;
            }
            if (is_dir($legacyPath)) {
                @rmdir($legacyPath);
                continue;
            }
            if (!is_file($legacyPath)) continue;
            if (str_starts_with($entry, '.pending-') && str_ends_with($entry, '.tmp')) {
                $mtime = @filemtime($legacyPath);
                if (is_int($mtime) && $mtime + GrantValidator::MAX_TTL + GrantValidator::CLOCK_SKEW <= $now) {
                    if (@unlink($legacyPath)) $removed++;
                } elseif (file_exists($currentPath) || !@rename($legacyPath, $currentPath)) {
                    @unlink($legacyPath);
                }
                continue;
            }
            if (!str_ends_with($entry, '.json')) {
                if (file_exists($currentPath) || !@rename($legacyPath, $currentPath)) @unlink($legacyPath);
                continue;
            }
            if ($expired($legacyPath)) {
                if (@unlink($legacyPath)) $removed++;
                continue;
            }
            if (file_exists($currentPath)) {
                @unlink($legacyPath);
                continue;
            }
            $log = $this->logPath($category, $otherSlot);
            $line = $entry . "\n";
            $written = @file_put_contents($log, $line, FILE_APPEND | LOCK_EX);
            if ($written === false || $written !== strlen($line)) break;
            @chmod($log, 0600);
            if (!@rename($legacyPath, $currentPath)) continue;
        }
    }

    private function directoryIterator(string $dir): \Iterator {
        $factory = $this->config->get('directory_iterator_factory');
        if (is_callable($factory)) {
            $iterator = $factory($dir);
            if ($iterator instanceof \Iterator) return $iterator;
        }
        return new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS);
    }

    private function enqueueCleanupEntry(string $category, string $entry): void {
        $lock = @fopen($this->lockPath($category), 'c');
        if (!is_resource($lock)) throw new \RuntimeException('playback_session_store_unavailable');
        @chmod($this->lockPath($category), 0600);
        try {
            if (!@flock($lock, LOCK_EX)) throw new \RuntimeException('playback_session_store_unavailable');
            $state = $this->readState($category);
            if ($state === null) {
                $dir = $this->categoryDirectory($category);
                if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new \RuntimeException('playback_session_store_unavailable');
                $state = ['active' => 'a', 'offset' => 0];
                if (!$this->writeState($category, $state)) throw new \RuntimeException('playback_session_store_unavailable');
                if (!is_file($this->logPath($category, 'a'))) {
                    @file_put_contents($this->logPath($category, 'a'), '');
                    @chmod($this->logPath($category, 'a'), 0600);
                }
            }
            $slot = $state['active'] === 'a' ? 'b' : 'a';
            $log = $this->logPath($category, $slot);
            $written = @file_put_contents($log, $entry . "\n", FILE_APPEND | LOCK_EX);
            if ($written === false || $written !== strlen($entry) + 1) throw new \RuntimeException('playback_session_store_unavailable');
            @chmod($log, 0600);
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function pendingFile(string $dir, string $json, string $category): string {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $entry = '.pending-' . bin2hex(random_bytes(12)) . '.tmp';
            $this->enqueueCleanupEntry($category, $entry);
            $tmp = $dir . '/' . $entry;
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

    private function categoryDirectory(string $category): string {
        return $category === 'jti' ? $this->runtimeDir . '/sessions/jti' : $this->dir;
    }
    private function jtiDirectory(bool $create = true): string {
        $dir = $this->categoryDirectory('jti');
        if (!is_dir($dir)) {
            if (!$create) return '';
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) throw new \RuntimeException('playback_session_store_unavailable');
            @chmod($dir, 0700);
            @file_put_contents($this->migrationMarkerPath('jti'), '1', LOCK_EX);
            @chmod($this->migrationMarkerPath('jti'), 0600);
        }
        return $dir;
    }
    private function legacyDir(string $category): string { return $this->runtimeDir . '/.legacy-' . $category; }
    private function lockPath(string $category): string { return $this->runtimeDir . '/.cleanup-' . $category . '.lock'; }
    private function statePath(string $category): string { return $this->runtimeDir . '/.cleanup-' . $category . '.state'; }
    private function migrationMarkerPath(string $category): string { return $this->runtimeDir . '/.migration-' . $category . '.done'; }
    private function logPath(string $category, string $slot): string { return $this->runtimeDir . '/.cleanup-' . $category . '-' . $slot . '.log'; }
    private function readState(string $category): ?array {
        $raw = @file_get_contents($this->statePath($category));
        if (!is_string($raw)) return null;
        $data = json_decode($raw, true);
        if (!is_array($data)) return null;
        $active = ($data['active'] ?? 'a') === 'b' ? 'b' : 'a';
        $offset = is_int($data['offset'] ?? null) ? $data['offset'] : (int) ($data['offset'] ?? 0);
        return ['active' => $active, 'offset' => $offset];
    }
    private function writeState(string $category, array $state): bool {
        try {
            $json = json_encode($state, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return false;
        }
        $tmp = $this->runtimeDir . '/.cleanup-' . $category . '.state.' . bin2hex(random_bytes(6)) . '.tmp';
        $written = @file_put_contents($tmp, $json, LOCK_EX);
        if ($written === false || $written !== strlen($json) || !@chmod($tmp, 0600)) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $this->statePath($category))) {
            @unlink($tmp);
            return false;
        }
        return true;
    }
    private static function timestampValue(mixed $value): ?int {
        if (is_int($value) && $value >= 0) return $value;
        if (is_string($value) && preg_match('/^\d{1,12}$/D', $value) === 1) return (int) $value;
        if (is_float($value) && $value >= 0 && floor($value) === $value) return (int) $value;
        return null;
    }
    private function limit(): int {
        return min(5000, max(1, (int) $this->config->get('sweep_limit', 200)));
    }
    private function scanLimit(): int {
        $limit = $this->limit();
        return min(50000, max(1, (int) $this->config->get('sweep_scan_limit', max(100, $limit * 10))));
    }
}
