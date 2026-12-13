<?php
declare(strict_types=1);

namespace Delnavazan\Gateway;

/** Append-only playback access evidence. Never stores a raw grant or token. */
final class AccessLog {
    public function __construct(private Config $config) {}
    /** Coarse counters for monitoring. No principal, grant or token data is returned. */
    public function summary(int $windowSeconds = 3600): array {
        $file = (string) $this->config->get('access_log');
        $out = ['allow' => 0, 'refuse' => 0, 'unavailable' => 0];
        $cutoff = time() - max(60, $windowSeconds);
        $limit = max(4096, (int) $this->config->get('access_log_summary_bytes', 1048576));
        $this->countTail($file, $limit, $cutoff, $out);
        $this->countTail($file . '.1', $limit, $cutoff, $out);
        return $out;
    }

    /** Read at most $limit trailing bytes so metrics stay bounded as the log grows. */
    private function countTail(string $file, int $limit, int $cutoff, array &$out): void {
        if (!is_file($file)) return;
        $size = @filesize($file);
        if (!is_int($size) || $size < 1) return;
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) return;
        $offset = max(0, $size - $limit);
        if ($offset > 0) {
            @fseek($handle, $offset);
            @fgets($handle); // the first partial line cannot be trusted
        }
        while (($line = @fgets($handle)) !== false) {
            $entry = json_decode($line, true);
            if (!is_array($entry) || (int) strtotime((string) ($entry['at'] ?? '')) < $cutoff) continue;
            $event = (string) ($entry['event'] ?? '');
            if ($event === 'allow') $out['allow']++;
            elseif ($event === 'refuse') {
                $out['refuse']++;
                if (($entry['reason'] ?? '') === 'archive_temporarily_unavailable') $out['unavailable']++;
            }
        }
        fclose($handle);
    }

    public function write(string $event, array $context = []): void {
        $file = (string) $this->config->get('access_log');
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) return;
        $this->rotate($file, max(65536, (int) $this->config->get('access_log_max_bytes', 10485760)));
        $entry = array_merge(['at' => gmdate('c'), 'event' => $event], $context);
        unset($entry['grant'], $entry['token'], $entry['secret']);
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n";
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        @chmod($file, 0600);
    }

    /** Keep exactly one rotated file; the lock serialises concurrent rotations. */
    private function rotate(string $file, int $max): void {
        clearstatcache(true, $file);
        $size = @filesize($file);
        if (!is_int($size) || $size < $max) return;
        $lock = @fopen($file . '.lock', 'c');
        if (!is_resource($lock)) return;
        try {
            if (!@flock($lock, LOCK_EX)) return;
            clearstatcache(true, $file);
            $size = @filesize($file);
            if (is_int($size) && $size >= $max) @rename($file, $file . '.1');
            @flock($lock, LOCK_UN);
        } finally {
            fclose($lock);
            @chmod($file . '.lock', 0600);
        }
    }
}
