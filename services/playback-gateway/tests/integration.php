<?php
declare(strict_types=1);

require __DIR__ . '/../../recorder-archiver/src/autoload.php';
require __DIR__ . '/../src/autoload.php';

use Delnavazan\Gateway\ConcurrencyLimiter;
use Delnavazan\Gateway\Config as GatewayConfig;
use Delnavazan\Recorder\Media\SyntheticMedia;
use Delnavazan\Recorder\Signer;
use Delnavazan\Recorder\Support;

function dzn_gw_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function dzn_gw_cleanup(string $path): void {
    if (!is_dir($path)) return;
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($path);
}
function dzn_gw_tmp(): string {
    $path = rtrim((string) (getenv('DZN_SERVICE_TEST_DIR') ?: sys_get_temp_dir()), '/') . '/dzn-gateway-' . bin2hex(random_bytes(4));
    if (!mkdir($path, 0700, true) && !is_dir($path)) throw new RuntimeException('gateway test dir failed');
    return $path;
}
function dzn_gw_dir_order(string $dir, array $names): array {
    $wanted = array_flip($names);
    $order = [];
    $handle = @opendir($dir);
    if (!is_resource($handle)) return [];
    try {
        while (($entry = @readdir($handle)) !== false) if (isset($wanted[$entry])) $order[] = $entry;
    } finally {
        @closedir($handle);
    }
    return $order;
}
final class DznCountedDirectoryIterator implements Iterator {
    public static int $reads = 0;
    public static int $opens = 0;
    private \FilesystemIterator $inner;
    public function __construct(string $dir) {
        self::$opens++;
        self::$reads++; // constructing the directory handle reads the first entry
        $this->inner = new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS);
    }
    public function current(): mixed { return $this->inner->current(); }
    public function key(): mixed { return $this->inner->key(); }
    public function next(): void { self::$reads++; $this->inner->next(); }
    public function rewind(): void { self::$reads++; $this->inner->rewind(); }
    public function valid(): bool { return $this->inner->valid(); }
}
function dzn_gw_active_log(string $root, string $category): string {
    $state = json_decode((string) @file_get_contents($root . '/.cleanup-' . $category . '.state'), true);
    $slot = is_array($state) && ($state['active'] ?? 'a') === 'b' ? 'b' : 'a';
    return $root . '/.cleanup-' . $category . '-' . $slot . '.log';
}
function dzn_gw_feed_log(string $root, string $category): string {
    $state = json_decode((string) @file_get_contents($root . '/.cleanup-' . $category . '.state'), true);
    $slot = is_array($state) && ($state['active'] ?? 'a') === 'b' ? 'a' : 'b';
    return $root . '/.cleanup-' . $category . '-' . $slot . '.log';
}
function dzn_gw_curl(string $method, string $url, array $headers = [], ?string $body = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $headers]);
    if ($method === 'HEAD') curl_setopt($ch, CURLOPT_NOBODY, true);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $raw = is_string($raw) ? $raw : '';
    return ['status' => $status, 'headers' => substr($raw, 0, $headerSize), 'body' => substr($raw, $headerSize)];
}
function dzn_gw_grant(string $secret, string $kid, array $payload, int $ttl = 120, string $audience = 'recording-playback-gateway'): array {
    return Signer::sign($payload, $secret, $kid, $audience, time(), $ttl);
}
function dzn_gw_wait(string $url, array $headers = []): bool {
    for ($i = 0; $i < 40; $i++) {
        $r = dzn_gw_curl('GET', $url, $headers);
        if ($r['status'] === 200) return true;
        usleep(100000);
    }
    return false;
}
/**
 * OPS-05: playback resources stay bounded. These checks run without HTTP so they can
 * exercise rotation, pruning and replay-marker retention deterministically.
 */
function dzn_gw_resource_bounds(): void {
    $sessionStoreSource = (string) file_get_contents(__DIR__ . '/../src/SessionStore.php');
    dzn_gw_assert(!str_contains($sessionStoreSource, 'glob('), 'SessionStore cleanup must not materialise a full-directory glob array');
    dzn_gw_assert(!str_contains($sessionStoreSource, 'readdir(') && !str_contains($sessionStoreSource, '->seek('), 'SessionStore cleanup must not use readdir or positional iterator seek');
    dzn_gw_assert(str_contains($sessionStoreSource, 'cleanupQueue') && str_contains($sessionStoreSource, 'fseek(') && str_contains($sessionStoreSource, 'cleanup-'), 'SessionStore cleanup must traverse an indexed log with a byte-offset fseek cursor');

    $root = dzn_gw_tmp();
    try {
        $logPath = $root . '/access.jsonl';
        $log = new \Delnavazan\Gateway\AccessLog(new GatewayConfig([
            'access_log' => $logPath,
            'access_log_max_bytes' => 65536,
            'access_log_summary_bytes' => 4096,
        ]));
        dzn_gw_assert($log->summary(3600) === ['allow' => 0, 'refuse' => 0, 'unavailable' => 0], 'missing access log must summarise as zero');
        for ($i = 0; $i < 900; $i++) {
            if ($i % 2 === 0) $log->write('allow', ['principal_id' => $i]);
            else $log->write('refuse', ['principal_id' => $i, 'reason' => 'archive_temporarily_unavailable']);
        }
        dzn_gw_assert(is_file($logPath . '.1'), 'access log must rotate once it reaches the size cap');
        $summary = $log->summary(3600);
        dzn_gw_assert($summary['allow'] > 0 && $summary['refuse'] > 0 && $summary['unavailable'] > 0, 'summary must count the retained rotated window');
        dzn_gw_assert(substr(sprintf('%o', fileperms($logPath)), -4) === '0600', 'access log must stay private');
        $boundedPath = $root . '/bounded.jsonl';
        $bounded = new \Delnavazan\Gateway\AccessLog(new GatewayConfig([
            'access_log' => $boundedPath,
            'access_log_max_bytes' => 10485760,
            'access_log_summary_bytes' => 4096,
        ]));
        file_put_contents($boundedPath, str_repeat('x', 6000) . "\n" . json_encode(['at' => gmdate('c'), 'event' => 'allow']) . "\n");
        dzn_gw_assert($bounded->summary(3600)['allow'] === 1, 'summary must read a bounded tail and ignore unparseable prefix bytes');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Ticket cleanup removes at most sweep_limit expired tickets per pass via the log queue.
    $root = dzn_gw_tmp();
    try {
        $config = new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 120, 'sweep_limit' => 2, 'sweep_scan_limit' => 100, 'maintenance_interval_seconds' => 60]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $store->maintenance(time(), true);
        $dir = $root . '/sessions';
        $active = $store->create(['ok' => 1]);
        $expiredStore = new \Delnavazan\Gateway\SessionStore(new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => -10, 'sweep_limit' => 2, 'sweep_scan_limit' => 100, 'maintenance_interval_seconds' => 60]));
        for ($i = 1; $i <= 5; $i++) $expiredStore->create(['expired' => $i]);
        $store->maintenance(time(), true);
        dzn_gw_assert(count(glob($dir . '/*.json') ?: []) === 4, 'maintenance must remove no more than the sweep limit');
        $store->maintenance(time(), true);
        dzn_gw_assert(count(glob($dir . '/*.json') ?: []) === 2, 'the next bounded maintenance run must remove the next expired tickets');
        $store->maintenance(time(), true);
        $remaining = glob($dir . '/*.json') ?: [];
        dzn_gw_assert(count($remaining) === 1 && basename($remaining[0]) === $active . '.json', 'maintenance must remove expired tickets and keep active ones');
        dzn_gw_assert(substr(sprintf('%o', fileperms($remaining[0])), -4) === '0600', 'tickets must stay private');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Legacy flat directory: one-time bounded rotation/migration with counted directory reads.
    $root = dzn_gw_tmp();
    try {
        $factory = static fn(string $dir): Iterator => new DznCountedDirectoryIterator($dir);
        $config = new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 120, 'sweep_limit' => 50, 'sweep_scan_limit' => 4, 'maintenance_interval_seconds' => 60, 'directory_iterator_factory' => $factory]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $dir = $root . '/sessions';
        $names = [];
        for ($i = 1; $i <= 8; $i++) {
            $name = str_pad(dechex($i), 48, '0', STR_PAD_LEFT) . '.json';
            $names[] = $name;
            file_put_contents($dir . '/' . $name, '{}');
        }
        $order = dzn_gw_dir_order($dir, $names);
        dzn_gw_assert(count($order) === 8, 'legacy ticket fixture must contain all eight files');
        $live = array_slice($order, 0, 4);
        $expired = array_slice($order, 4);
        foreach ($live as $name) file_put_contents($dir . '/' . $name, json_encode(['payload' => ['ok' => 1], 'expires_at' => time() + 300]));
        foreach ($expired as $name) file_put_contents($dir . '/' . $name, json_encode(['payload' => ['ok' => 1], 'expires_at' => time() - 60]));
        file_put_contents($root . '/.sessions-cleanup-cursor', '9999'); // retired positional cursor must be ignored
        $passes = 0;
        do {
            DznCountedDirectoryIterator::$reads = 0;
            $store->maintenance(time(), true);
            $passes++;
            dzn_gw_assert(DznCountedDirectoryIterator::$reads > 0 && DznCountedDirectoryIterator::$reads <= 5, 'one legacy migration pass must read at most scan_limit + iterator initialization entries, reads=' . DznCountedDirectoryIterator::$reads);
        } while (is_dir($root . '/.legacy-tickets') && $passes < 6);
        dzn_gw_assert(!is_dir($root . '/.legacy-tickets'), 'bounded legacy passes must drain the legacy directory');
        foreach ($expired as $name) dzn_gw_assert(!is_file($dir . '/' . $name), 'legacy expired ticket must be removed');
        foreach ($live as $name) dzn_gw_assert(is_file($dir . '/' . $name), 'legacy live ticket must be migrated back to the flat directory');
        DznCountedDirectoryIterator::$reads = 0;
        $store->maintenance(time(), true);
        dzn_gw_assert(DznCountedDirectoryIterator::$reads === 0, 'indexed cleanup must not open the data directory at all');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Real pre-upgrade directory: retired control files do not block the low-scan legacy migration.
    $root = dzn_gw_tmp();
    try {
        $config = new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 120, 'sweep_limit' => 50, 'sweep_scan_limit' => 1, 'maintenance_interval_seconds' => 60]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $legacyName = str_pad('dead', 48, '0', STR_PAD_LEFT) . '.json';
        file_put_contents($root . '/sessions/.maintenance.lock', 'lock');
        file_put_contents($root . '/sessions/.maintenance-at', (string) time());
        file_put_contents($root . '/sessions/' . $legacyName, json_encode(['payload' => ['old' => 1], 'expires_at' => time() - 60]));
        $store->maintenance(time(), true);
        dzn_gw_assert(!is_dir($root . '/.legacy-tickets'), 'retired control files must not keep the legacy directory alive');
        dzn_gw_assert(is_file($root . '/.migration-tickets.done'), 'legacy migration must complete after clearing retired control artifacts');
        dzn_gw_assert(!is_file($root . '/sessions/' . $legacyName) && !is_file($root . '/.legacy-tickets/' . $legacyName), 'expired pre-upgrade ticket must be migrated and removed with scan_limit=1');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Failed migration-marker write must not cause live-session directory rotation to repeat.
    $root = dzn_gw_tmp();
    try {
        $config = new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 120, 'sweep_limit' => 50, 'sweep_scan_limit' => 4, 'maintenance_interval_seconds' => 60]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $liveName = str_pad('beef', 48, '0', STR_PAD_LEFT) . '.json';
        file_put_contents($root . '/sessions/' . $liveName, json_encode(['payload' => ['live' => 1], 'expires_at' => time() + 300]));
        mkdir($root . '/.migration-tickets.done', 0700, true); // force file_put_contents/marker failure
        $store->maintenance(time(), true);
        dzn_gw_assert(is_file($root . '/sessions/' . $liveName) && is_dir($root . '/.legacy-tickets'), 'failed marker write must leave a migration sentinel and keep the live ticket in sessions');
        $sessionsInode = fileinode($root . '/sessions');
        $store->maintenance(time(), true);
        dzn_gw_assert(fileinode($root . '/sessions') === $sessionsInode, 'failed marker write must not rotate the live session directory on the next maintenance pass');
        dzn_gw_assert(is_file($root . '/sessions/' . $liveName), 'live ticket must stay in the original sessions directory while marker retry is pending');
        rmdir($root . '/.migration-tickets.done');
        $store->maintenance(time(), true);
        dzn_gw_assert(!is_dir($root . '/.legacy-tickets') && is_file($root . '/.migration-tickets.done'), 'retrying the marker write must complete migration without another directory rotation');
        dzn_gw_assert(is_file($root . '/sessions/' . $liveName), 'live ticket must remain after migration marker recovery');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Publishing before the first sweep must still migrate a pre-upgrade legacy file.
    $root = dzn_gw_tmp();
    try {
        $config = new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 120, 'sweep_limit' => 50, 'sweep_scan_limit' => 4, 'maintenance_interval_seconds' => 60]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $oldName = str_pad('abcdef', 48, '0', STR_PAD_LEFT) . '.json';
        file_put_contents($root . '/sessions/' . $oldName, json_encode(['payload' => ['old' => 1], 'expires_at' => time() - 60]));
        $newId = $store->create(['new' => 1]);
        for ($i = 0; $i < 12 && (is_file($root . '/sessions/' . $oldName) || is_dir($root . '/.legacy-tickets') || is_file($root . '/.legacy-tickets/' . $oldName)); $i++) {
            $store->maintenance(time(), true);
        }
        dzn_gw_assert(!is_file($root . '/sessions/' . $oldName) && !is_file($root . '/.legacy-tickets/' . $oldName), 'a pre-upgrade ticket must migrate and expire even when published before the first sweep');
        dzn_gw_assert(is_file($root . '/sessions/' . $newId . '.json'), 'a ticket published before the first sweep must return to the flat directory');
        dzn_gw_assert(is_file($root . '/.migration-tickets.done'), 'legacy ticket migration must be tracked separately from publishing state');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Legacy migration shares the sweep_limit removal budget with indexed cleanup.
    $root = dzn_gw_tmp();
    try {
        $config = new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 120, 'sweep_limit' => 1, 'sweep_scan_limit' => 4, 'maintenance_interval_seconds' => 60]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $names = [];
        for ($i = 1; $i <= 4; $i++) {
            $name = str_pad(dechex($i), 48, '0', STR_PAD_LEFT) . '.json';
            $names[] = $name;
            file_put_contents($root . '/sessions/' . $name, json_encode(['payload' => ['ok' => 1], 'expires_at' => time() - 60]));
        }
        $store->maintenance(time(), true);
        $remaining = 0;
        foreach ($names as $name) if (is_file($root . '/sessions/' . $name) || is_file($root . '/.legacy-tickets/' . $name)) $remaining++;
        dzn_gw_assert($remaining === 3, 'one legacy migration pass must delete no more than sweep_limit (1), remaining=' . $remaining);
    } finally {
        dzn_gw_cleanup($root);
    }

    // Continuous publishing cannot postpone rotation of a requeued live ticket past its expiry.
    $root = dzn_gw_tmp();
    try {
        $config = new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 300, 'sweep_limit' => 50, 'sweep_scan_limit' => 1, 'maintenance_interval_seconds' => 60]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $store->maintenance(time(), true);
        $earlierId = $store->create(['earlier' => 1]);
        $earlierPath = $root . '/sessions/' . $earlierId . '.json';
        file_put_contents($earlierPath, json_encode(['payload' => ['earlier' => 1], 'expires_at' => time() + 5]));
        for ($i = 1; $i <= 50; $i++) {
            $store->create(['new' => $i]);
            $store->maintenance(time() + $i, true);
        }
        dzn_gw_assert(!is_file($earlierPath), 'continuous publishing must not starve a requeued ticket past expiry and 50 passes');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Failed requeue writes and interrupted rotation keep the old index/log recoverable.
    $root = dzn_gw_tmp();
    try {
        $factory = static fn(string $dir): Iterator => new DznCountedDirectoryIterator($dir);
        $config = new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => -10, 'sweep_limit' => 50, 'sweep_scan_limit' => 10, 'maintenance_interval_seconds' => 60, 'directory_iterator_factory' => $factory]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $store->maintenance(time(), true);
        $id = $store->create(['expired' => 1]);
        $path = $root . '/sessions/' . $id . '.json';
        // Interrupted rotation: read-only runtime dir blocks atomic state save, so the old active log must survive.
        chmod($root, 0555);
        try { $store->maintenance(time(), true); } finally { chmod($root, 0700); }
        dzn_gw_assert(is_file($path), 'failed state save during rotation must not delete the ticket');
        for ($i = 0; $i < 5 && is_file($path); $i++) $store->maintenance(time(), true);
        dzn_gw_assert(!is_file($path), 'cleanup must recover and expire the ticket after the failed rotation state save');

        // Failed requeue log write: make the inactive log path unwritable as a directory so opening it fails;
        // the state offset and active log must remain intact and recover when the obstruction is removed.
        $id2 = $store->create(['expired' => 2]);
        $path2 = $root . '/sessions/' . $id2 . '.json';
        $statePath = $root . '/.cleanup-tickets.state';
        $state = json_decode((string) file_get_contents($statePath), true);
        $activeSlot = $state['active']; $otherSlot = $activeSlot === 'a' ? 'b' : 'a';
        $activeLog = $root . '/.cleanup-tickets-' . $activeSlot . '.log';
        $otherLog = $root . '/.cleanup-tickets-' . $otherSlot . '.log';
        file_put_contents($activeLog, $id2 . ".json\n");
        file_put_contents($statePath, json_encode(['active' => $activeSlot, 'offset' => 0]));
        @unlink($otherLog);
        mkdir($otherLog, 0700, true);
        try {
            $store->maintenance(time(), true);
            dzn_gw_assert(is_file($path2), 'failed requeue log open must leave the live entry scheduled');
            $after = json_decode((string) file_get_contents($statePath), true);
            dzn_gw_assert((int) ($after['offset'] ?? -1) === 0 && ($after['active'] ?? '') === $activeSlot, 'failed requeue log open must not advance the cleanup cursor or swap logs');
        } finally {
            rmdir($otherLog);
        }
        for ($i = 0; $i < 5 && is_file($path2); $i++) $store->maintenance(time(), true);
        dzn_gw_assert(!is_file($path2), 'expired entry must be processed after the failed requeue write is repaired');

        // Short first requeue write must roll back only its own bytes and preserve pre-existing inactive-log entries.
        $liveConfig = new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 120, 'sweep_limit' => 50, 'sweep_scan_limit' => 10, 'maintenance_interval_seconds' => 60]);
        $liveStore = new \Delnavazan\Gateway\SessionStore($liveConfig);
        $preId = $liveStore->create(['pre' => 1]);
        $liveId = $liveStore->create(['live' => 1]);
        $prePath = $root . '/sessions/' . $preId . '.json';
        $livePath = $root . '/sessions/' . $liveId . '.json';
        $statePath = $root . '/.cleanup-tickets.state';
        $state = json_decode((string) file_get_contents($statePath), true);
        $activeSlot = $state['active']; $otherSlot = $activeSlot === 'a' ? 'b' : 'a';
        $activeLog = $root . '/.cleanup-tickets-' . $activeSlot . '.log';
        $otherLog = $root . '/.cleanup-tickets-' . $otherSlot . '.log';
        $otherBefore = (string) file_get_contents($otherLog);
        file_put_contents($activeLog, $liveId . ".json\n");
        file_put_contents($statePath, json_encode(['active' => $activeSlot, 'offset' => 0]));
        $shortWriter = new \Delnavazan\Gateway\SessionStore(new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 120, 'sweep_limit' => 50, 'sweep_scan_limit' => 10, 'maintenance_interval_seconds' => 60, 'cleanup_log_writer' => static function ($handle, string $line): int {
            @fwrite($handle, substr($line, 0, 3));
            return 3;
        }]));
        $shortWriter->maintenance(time(), true);
        dzn_gw_assert(is_file($prePath) && is_file($livePath), 'failed first requeue write must keep both published tickets');
        dzn_gw_assert((string) file_get_contents($otherLog) === $otherBefore, 'failed first requeue write must not erase pre-existing inactive-log entries');
        $afterShort = json_decode((string) file_get_contents($statePath), true);
        dzn_gw_assert((int) ($afterShort['offset'] ?? -1) === 0 && ($afterShort['active'] ?? '') === $activeSlot, 'short requeue write must not advance the cursor');
        file_put_contents($livePath, json_encode(['payload' => ['live' => 1], 'expires_at' => time() - 10]));
        for ($i = 0; $i < 8 && is_file($livePath); $i++) $liveStore->maintenance(time(), true);
        dzn_gw_assert(!is_file($livePath) && is_file($prePath), 'repaired cleanup must remove the expired ticket while preserving the pre-existing live entry');
    } finally {
        @chmod($root, 0700);
        dzn_gw_cleanup($root);
    }

    // Mixed live/expired tickets via the indexed log: bounded passes progress with zero directory reads.
    $root = dzn_gw_tmp();
    try {
        $factory = static fn(string $dir): Iterator => new DznCountedDirectoryIterator($dir);
        $store = new \Delnavazan\Gateway\SessionStore(new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => 120, 'sweep_limit' => 50, 'sweep_scan_limit' => 4, 'maintenance_interval_seconds' => 60, 'directory_iterator_factory' => $factory]));
        $expiredStore = new \Delnavazan\Gateway\SessionStore(new GatewayConfig(['runtime_dir' => $root, 'ticket_ttl_seconds' => -10, 'sweep_limit' => 50, 'sweep_scan_limit' => 4, 'maintenance_interval_seconds' => 60, 'directory_iterator_factory' => $factory]));
        $store->maintenance(time(), true);
        $dir = $root . '/sessions';
        $liveIds = [];
        for ($i = 1; $i <= 4; $i++) $liveIds[] = $store->create(['live' => $i]);
        $expiredIds = [];
        for ($i = 1; $i <= 4; $i++) $expiredIds[] = $expiredStore->create(['expired' => $i]);
        $passes = 0;
        do {
            DznCountedDirectoryIterator::$reads = 0;
            $store->maintenance(time(), true);
            $passes++;
            dzn_gw_assert(DznCountedDirectoryIterator::$reads === 0, 'ticket log cleanup must not read directory entries');
            $left = 0;
            foreach ($expiredIds as $id) if (is_file($dir . '/' . $id . '.json')) $left++;
        } while ($left > 0 && $passes < 20);
        dzn_gw_assert($left === 0, 'bounded ticket log passes must eventually remove every expired ticket');
        foreach ($liveIds as $id) dzn_gw_assert(is_file($dir . '/' . $id . '.json'), 'live ticket must remain after mixed cleanup');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Replay markers sampled by the log queue, malformed/inconsistent metadata, temp safety, late/invalid byte cursor.
    $root = dzn_gw_tmp();
    try {
        $factory = static fn(string $dir): Iterator => new DznCountedDirectoryIterator($dir);
        $config = new GatewayConfig(['runtime_dir' => $root, 'sweep_limit' => 50, 'sweep_scan_limit' => 100, 'maintenance_interval_seconds' => 60, 'directory_iterator_factory' => $factory]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $store->maintenance(time(), true);
        $dir = $root . '/sessions/jti';
        $expiresAt = time() + 300;
        $store->recordJti('live-grant', $expiresAt);
        $marker = $dir . '/' . hash('sha256', 'live-grant') . '.json';
        dzn_gw_assert(is_file($marker), 'grant replay marker must be durable');
        $store->maintenance($expiresAt + 30, true);
        dzn_gw_assert(is_file($marker), 'replay marker must survive while the grant can still validate');
        $duplicate = false;
        try { $store->recordJti('live-grant', $expiresAt); } catch (RuntimeException $e) { $duplicate = $e->getMessage() === 'playback_grant_replayed'; }
        dzn_gw_assert($duplicate, 'duplicate grant jti must be refused while the marker is retained');
        $store->maintenance($expiresAt + 61, true);
        dzn_gw_assert(!is_file($marker), 'replay marker must be pruned after expiry plus clock skew');
        $store->recordJti('live-grant', $expiresAt);
        dzn_gw_assert(is_file($marker), 'replay marker may be recreated after safe pruning');

        $legacyGrant = $dir . '/' . hash('sha256', 'legacy-grant') . '.json';
        $store->recordJti('legacy-grant', $expiresAt);
        file_put_contents($legacyGrant, json_encode(['created_at' => time() - 601]));
        $store->maintenance(time(), true);
        dzn_gw_assert(!is_file($legacyGrant), 'legacy replay markers must expire after the maximum grant lifetime');

        $partial = $dir . '/.pending-inflight.tmp';
        $staleTemp = $dir . '/.pending-stale.tmp';
        file_put_contents($partial, '{"created_at":');
        file_put_contents($staleTemp, '{"created_at":');
        touch($staleTemp, time() - 400);
        file_put_contents(dzn_gw_feed_log($root, 'jti'), ".pending-inflight.tmp\n.pending-stale.tmp\n", FILE_APPEND | LOCK_EX);
        for ($i = 0; $i < 8 && is_file($staleTemp); $i++) $store->maintenance(time(), true);
        dzn_gw_assert(is_file($partial), 'maintenance must not delete an in-flight temporary replay marker');
        dzn_gw_assert(!is_file($staleTemp), 'maintenance must prune a stale temporary replay marker after the maximum grant lifetime');

        $malformedFresh = $dir . '/' . hash('sha256', 'fresh-malformed') . '.json';
        $malformedStale = $dir . '/' . hash('sha256', 'stale-malformed') . '.json';
        $inconsistentFresh = $dir . '/' . hash('sha256', 'inconsistent-malformed') . '.json';
        $store->recordJti('fresh-malformed', $expiresAt);
        file_put_contents($malformedFresh, '{}');
        $store->recordJti('stale-malformed', $expiresAt);
        file_put_contents($malformedStale, '{}');
        touch($malformedStale, time() - 400);
        $store->recordJti('inconsistent-malformed', $expiresAt);
        file_put_contents($inconsistentFresh, json_encode(['created_at' => time() - 30, 'expires_at' => time() - 60]));
        for ($i = 0; $i < 10 && is_file($malformedStale); $i++) $store->maintenance(time(), true);
        dzn_gw_assert(is_file($malformedFresh), 'a fresh replay marker with missing metadata must be retained conservatively');
        dzn_gw_assert(!is_file($malformedStale), 'a malformed replay marker must be pruned only after the conservative maximum lifetime');
        dzn_gw_assert(is_file($inconsistentFresh), 'a fresh marker whose positive expiry precedes creation must be retained conservatively');
        dzn_gw_assert(is_array(json_decode((string) file_get_contents($marker), true)), 'published replay marker must always contain complete JSON');

        for ($i = 0; $i < 10 && is_file($inconsistentFresh); $i++) $store->maintenance(time() + 400, true);
        dzn_gw_assert(!is_file($inconsistentFresh), 'an inconsistent marker must be pruned after the conservative maximum lifetime');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Mixed live/expired markers via the log queue, plus late and invalid byte cursors.
    $root = dzn_gw_tmp();
    try {
        $factory = static fn(string $dir): Iterator => new DznCountedDirectoryIterator($dir);
        $config = new GatewayConfig(['runtime_dir' => $root, 'sweep_limit' => 50, 'sweep_scan_limit' => 4, 'maintenance_interval_seconds' => 60, 'directory_iterator_factory' => $factory]);
        $store = new \Delnavazan\Gateway\SessionStore($config);
        $store->maintenance(time(), true);
        $dir = $root . '/sessions/jti';
        $expiresAt = time() + 300;
        $liveMarkers = [];
        for ($i = 1; $i <= 4; $i++) {
            $store->recordJti('mix-live-' . $i, $expiresAt);
            $liveMarkers[] = $dir . '/' . hash('sha256', 'mix-live-' . $i) . '.json';
        }
        $expiredMarkers = [];
        for ($i = 1; $i <= 4; $i++) {
            $store->recordJti('mix-expired-' . $i, $expiresAt);
            $path = $dir . '/' . hash('sha256', 'mix-expired-' . $i) . '.json';
            file_put_contents($path, json_encode(['created_at' => time() - 1000, 'expires_at' => time() - 120]));
            $expiredMarkers[] = $path;
        }
        $passes = 0;
        do {
            DznCountedDirectoryIterator::$reads = 0;
            $store->maintenance(time(), true);
            $passes++;
            dzn_gw_assert(DznCountedDirectoryIterator::$reads === 0, 'marker log cleanup must not read directory entries');
            $left = 0;
            foreach ($expiredMarkers as $path) if (is_file($path)) $left++;
        } while ($left > 0 && $passes < 30);
        dzn_gw_assert($left === 0, 'bounded marker log passes must eventually remove every expired marker');
        foreach ($liveMarkers as $path) dzn_gw_assert(is_file($path), 'live marker must remain after mixed cleanup');

        $statePath = $root . '/.cleanup-jti.state';
        $lateGrant = $dir . '/' . hash('sha256', 'late-grant') . '.json';
        $store->recordJti('late-grant', $expiresAt);
        file_put_contents($lateGrant, json_encode(['created_at' => time() - 1000, 'expires_at' => time() - 120]));
        $state = json_decode((string) file_get_contents($statePath), true);
        $feedSlot = ($state['active'] ?? 'a') === 'b' ? 'a' : 'b';
        $feedLog = dzn_gw_feed_log($root, 'jti');
        $logRaw = (string) file_get_contents($feedLog);
        $lastLinePos = strrpos(rtrim($logRaw, "\n"), "\n");
        $lateOffset = $lastLinePos === false ? 0 : $lastLinePos + 1;
        file_put_contents($statePath, json_encode(['active' => $feedSlot, 'offset' => $lateOffset]));
        DznCountedDirectoryIterator::$reads = 0;
        $store->maintenance(time(), true);
        dzn_gw_assert(DznCountedDirectoryIterator::$reads === 0, 'late log cursor cleanup must not read directory entries');
        dzn_gw_assert(!is_file($lateGrant), 'late byte cursor pass must process the trailing expired marker');

        $invalidGrant = $dir . '/' . hash('sha256', 'invalid-grant') . '.json';
        $store->recordJti('invalid-grant', $expiresAt);
        file_put_contents($invalidGrant, json_encode(['created_at' => time() - 1000, 'expires_at' => time() - 120]));
        $state = json_decode((string) file_get_contents($statePath), true);
        file_put_contents($statePath, json_encode(['active' => $state['active'], 'offset' => 999999]));
        DznCountedDirectoryIterator::$reads = 0;
        $store->maintenance(time(), true);
        dzn_gw_assert(DznCountedDirectoryIterator::$reads === 0, 'invalid log cursor reset must not read directory entries');
        for ($i = 0; $i < 20 && is_file($invalidGrant); $i++) $store->maintenance(time(), true);
        dzn_gw_assert(!is_file($invalidGrant), 'invalid cursor reset must resume bounded progress and remove the expired marker');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Two connections racing the same jti: exactly one publisher wins; all others are refused.
    $root = dzn_gw_tmp();
    try {
        (new \Delnavazan\Gateway\SessionStore(new GatewayConfig(['runtime_dir' => $root, 'sweep_limit' => 50, 'sweep_scan_limit' => 50])))->maintenance(time(), true);
        $barrier = $root . '/go';
        $children = [];
        $pipes = [];
        $outputs = [];
        for ($i = 0; $i < 6; $i++) {
            $out = $root . '/race-' . $i . '.out';
            $outputs[] = $out;
            $env = array_merge(getenv(), [
                'DZN_GW_MODE' => 'race',
                'DZN_GW_ROOT' => $root,
                'DZN_GW_BARRIER' => $barrier,
                'DZN_GW_OUTPUT' => $out,
                'DZN_GW_JTI' => 'simultaneous-grant',
                'DZN_GW_EXPIRES' => (string) (time() + 300),
            ]);
            $child = proc_open([PHP_BINARY, __DIR__ . '/jti-worker.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p, $root, $env);
            dzn_gw_assert(is_resource($child), 'replay race worker must start');
            $children[] = $child;
            $pipes[] = $p;
        }
        usleep(100000);
        file_put_contents($barrier, 'go');
        foreach ($children as $i => $child) {
            $childStdout = stream_get_contents($pipes[$i][1]);
            $childStderr = stream_get_contents($pipes[$i][2]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            $code = proc_close($child);
            dzn_gw_assert($code === 0, 'replay race worker ' . $i . ' must exit cleanly, code=' . $code . ' result=' . (is_file($outputs[$i]) ? (string) file_get_contents($outputs[$i]) : 'none') . ' stderr=' . trim((string) $childStderr));
        }
        $results = array_map(static fn(string $path): string => is_file($path) ? trim((string) file_get_contents($path)) : '', $outputs);
        dzn_gw_assert(count(array_filter($results, static fn(string $value): bool => $value === 'ok')) === 1, 'exactly one concurrent publisher may create the replay marker');
        dzn_gw_assert(count(array_filter($results, static fn(string $value): bool => $value === 'playback_grant_replayed')) === 5, 'all losing concurrent publishers must be refused as replay');
        $marker = $root . '/sessions/jti/' . hash('sha256', 'simultaneous-grant') . '.json';
        dzn_gw_assert(is_array(json_decode((string) file_get_contents($marker), true)), 'racing publishers must leave one complete replay marker');
    } finally {
        dzn_gw_cleanup($root);
    }

    // Concurrent maintenance while a producer publishes markers: no unexpired marker disappears.
    $root = dzn_gw_tmp();
    try {
        (new \Delnavazan\Gateway\SessionStore(new GatewayConfig(['runtime_dir' => $root, 'sweep_limit' => 50, 'sweep_scan_limit' => 50])))->maintenance(time(), true);
        $barrier = $root . '/go';
        $stop = $root . '/stop';
        $producerOut = $root . '/producer.out';
        $maintainerOut = $root . '/maintainer.out';
        $expires = time() + 300;
        $baseEnv = array_merge(getenv(), [
            'DZN_GW_ROOT' => $root,
            'DZN_GW_BARRIER' => $barrier,
            'DZN_GW_EXPIRES' => (string) $expires,
        ]);
        $producer = proc_open([PHP_BINARY, __DIR__ . '/jti-worker.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $producerPipes, $root, array_merge($baseEnv, [
            'DZN_GW_MODE' => 'produce',
            'DZN_GW_OUTPUT' => $producerOut,
            'DZN_GW_COUNT' => '120',
        ]));
        $maintainer = proc_open([PHP_BINARY, __DIR__ . '/jti-worker.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $maintainerPipes, $root, array_merge($baseEnv, [
            'DZN_GW_MODE' => 'maintain',
            'DZN_GW_OUTPUT' => $maintainerOut,
            'DZN_GW_STOP' => $stop,
        ]));
        dzn_gw_assert(is_resource($producer) && is_resource($maintainer), 'concurrent producer and maintenance workers must start');
        usleep(100000);
        file_put_contents($barrier, 'go');
        $producerStdout = stream_get_contents($producerPipes[1]);
        $producerStderr = stream_get_contents($producerPipes[2]);
        fclose($producerPipes[1]);
        fclose($producerPipes[2]);
        $producerExit = proc_close($producer);
        file_put_contents($stop, 'stop');
        $maintainerStdout = stream_get_contents($maintainerPipes[1]);
        $maintainerStderr = stream_get_contents($maintainerPipes[2]);
        fclose($maintainerPipes[1]);
        fclose($maintainerPipes[2]);
        $maintainerExit = proc_close($maintainer);
        dzn_gw_assert($producerExit === 0 && trim((string) file_get_contents($producerOut)) === 'ok', 'producer must publish all replay markers cleanly, code=' . $producerExit . ' out=' . (is_file($producerOut) ? trim((string) file_get_contents($producerOut)) : 'none') . ' stderr=' . trim((string) $producerStderr));
        dzn_gw_assert($maintainerExit === 0 && trim((string) file_get_contents($maintainerOut)) === 'ok', 'maintenance worker must finish cleanly, code=' . $maintainerExit . ' out=' . (is_file($maintainerOut) ? trim((string) file_get_contents($maintainerOut)) : 'none') . ' stderr=' . trim((string) $maintainerStderr));
        $markers = glob($root . '/sessions/jti/*.json') ?: [];
        $complete = 0;
        foreach ($markers as $path) {
            $record = json_decode((string) file_get_contents($path), true);
            if (is_array($record) && (int) ($record['expires_at'] ?? 0) === $expires) $complete++;
        }
        dzn_gw_assert($complete === 120, 'concurrent maintenance must not remove any unexpired replay marker, complete=' . $complete);
    } finally {
        dzn_gw_cleanup($root);
    }
}

echo "Playback gateway integration: start\n";
dzn_gw_resource_bounds();
$root = dzn_gw_tmp();
$server = null;
try {
    $mbox = $root . '/mbox'; $lesson = Support::uid(); $recording = Support::uid(); $sha = hash('sha256', 'placeholder');
    mkdir($mbox, 0700, true);
    file_put_contents($mbox . '/.dzn-mount', 'mbox-test-node');
    $fixture = $root . '/fixture.mp4';
    $media = SyntheticMedia::writeMp4($fixture, 3000, 7);
    $sha = $media['sha256'];
    $objectKey = $lesson . '/' . $recording . '/1/' . $sha . '.mp4';
    $final = $mbox . '/' . $objectKey;
    mkdir(dirname($final), 0700, true);
    copy($fixture, $final); chmod($final, 0600);
    $secret = str_repeat('p', 64); $kid = 'test-playback-v1'; $adminToken = str_repeat('a', 48);
    $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!is_resource($probe)) throw new RuntimeException('free port probe failed');
    $socketName = stream_socket_get_name($probe, false);
    fclose($probe);
    $port = (int) substr((string) $socketName, strrpos((string) $socketName, ':') + 1);
    $env = array_merge(getenv(), [
        'DZN_PLAYBACK_SIGNING_SECRET' => $secret, 'DZN_PLAYBACK_KEY_ID' => $kid, 'DZN_PLAYBACK_ISSUER' => 'https://delnavazan.test/',
        'DZN_ARCHIVE_ROOT' => $mbox, 'DZN_ARCHIVE_MOUNT_MARKER' => $mbox . '/.dzn-mount',
        'DZN_PLAYBACK_RUNTIME_DIR' => $root . '/run', 'DZN_PLAYBACK_ACCESS_LOG' => $root . '/access.jsonl',
        'DZN_PLAYBACK_GLOBAL_CONCURRENCY' => '1', 'DZN_PLAYBACK_USER_CONCURRENCY' => '1',
        'DZN_PLAYBACK_BANDWIDTH_BPS' => '0', 'DZN_PLAYBACK_CHUNK_BYTES' => '32768', 'DZN_PLAYBACK_ADMIN_TOKEN' => $adminToken,
    ]);
    $cmd = escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(__DIR__ . '/../bin/router.php');
    $server = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
    $base = 'http://127.0.0.1:' . $port;
    dzn_gw_assert(dzn_gw_wait($base . '/health', ['Authorization: Bearer ' . $adminToken]), 'gateway must start');
    dzn_gw_assert(dzn_gw_curl('GET', $base . '/health')['status'] === 404, 'health must be hidden without the admin token');
    $health = dzn_gw_curl('GET', $base . '/health', ['Authorization: Bearer ' . $adminToken]);
    dzn_gw_assert($health['status'] === 200, 'health must accept the admin token');
    $metrics = dzn_gw_curl('GET', $base . '/metrics', ['Authorization: Bearer ' . $adminToken]);
    dzn_gw_assert($metrics['status'] === 200 && str_contains($metrics['body'], 'dzn_playback_service_up 1'), 'metrics must accept the admin token');
    $payload = [
        'iss' => 'https://delnavazan.test/', 'aud' => 'recording-playback-gateway', 'sub' => '42',
        'principal_type' => 'student', 'principal_id' => 22, 'recording_uid' => $recording,
        'content_version' => 1, 'lesson_id' => 101, 'scope' => 'stream', 'jti' => bin2hex(random_bytes(16)),
        'nbf' => time(), 'iat' => time(), 'exp' => time() + 120, 'archive_object_key' => $objectKey,
    ];
    $grant = dzn_gw_grant($secret, $kid, $payload);
    $session = dzn_gw_curl('POST', $base . '/session', ['Content-Type: application/json'], json_encode(['grant' => $grant]));
    dzn_gw_assert($session['status'] === 200, 'authorised grant must create a session');
    $sessionBody = json_decode($session['body'], true);
    dzn_gw_assert(is_array($sessionBody) && str_starts_with((string) $sessionBody['stream_url'], '/stream/'), 'session must return an opaque stream path');
    dzn_gw_assert(!str_contains((string) $sessionBody['stream_url'], $recording) && !str_contains((string) $sessionBody['stream_url'], 'grant'), 'stream URL must not contain recording or grant');
    $replayed = dzn_gw_curl('POST', $base . '/session', ['Content-Type: application/json'], json_encode(['grant' => $grant]));
    dzn_gw_assert($replayed['status'] === 403, 'replayed grant jti must be refused');
    $streamUrl = $base . $sessionBody['stream_url'];
    $full = dzn_gw_curl('GET', $streamUrl);
    dzn_gw_assert($full['status'] === 200 && strlen($full['body']) === filesize($final), 'full GET must stream the complete MP4');
    $range = dzn_gw_curl('GET', $streamUrl, ['Range: bytes=0-99']);
    dzn_gw_assert($range['status'] === 206 && strlen($range['body']) === 100, 'Range request must return 206 with exactly 100 bytes');
    dzn_gw_assert(str_contains($range['headers'], 'Content-Range: bytes 0-99/'), 'Range response must declare Content-Range');
    $head = dzn_gw_curl('HEAD', $streamUrl);
    dzn_gw_assert($head['status'] === 200 && $head['body'] === '' && stripos($head['headers'], 'Content-Length: ' . filesize($final)) !== false, 'HEAD must return metadata only');
    $midStart = 500; $midEnd = 1499;
    $middle = dzn_gw_curl('GET', $streamUrl, ['Range: bytes=' . $midStart . '-' . $midEnd]);
    dzn_gw_assert($middle['status'] === 206 && strlen($middle['body']) === 1000, 'seeking must return the requested middle range');
    dzn_gw_assert(substr($middle['body'], 0, 32) === substr(file_get_contents($final), $midStart, 32), 'range content must match the archive bytes');
    $suffix = dzn_gw_curl('GET', $streamUrl, ['Range: bytes=-64']);
    dzn_gw_assert($suffix['status'] === 206 && strlen($suffix['body']) === 64, 'suffix range must be supported');
    $invalid = dzn_gw_curl('GET', $streamUrl, ['Range: bytes=999999999-']);
    dzn_gw_assert($invalid['status'] === 416, 'unsatisfiable range must return 416');

    // Unauthorised grants.
    $tampered = $grant; $tampered['payload']['principal_id'] = 99;
    $r = dzn_gw_curl('POST', $base . '/session', ['Content-Type: application/json'], json_encode(['grant' => $tampered]));
    dzn_gw_assert($r['status'] === 403, 'tampered grant must be refused');
    $wrongAudience = dzn_gw_grant($secret, $kid, array_merge($payload, ['aud' => 'other']), 120, 'other');
    $r = dzn_gw_curl('POST', $base . '/session', ['Content-Type: application/json'], json_encode(['grant' => $wrongAudience]));
    dzn_gw_assert($r['status'] === 403, 'wrong audience must be refused');
    $expired = dzn_gw_grant($secret, $kid, array_merge($payload, ['jti' => bin2hex(random_bytes(16)), 'exp' => time() - 10]), 60);
    // Signature validity is short; expire the envelope metadata as well.
    $expired['meta']['issued_at'] = time() - 200; $expired['meta']['expires_at'] = time() - 100;
    $r = dzn_gw_curl('POST', $base . '/session', ['Content-Type: application/json'], json_encode(['grant' => $expired]));
    dzn_gw_assert($r['status'] === 403, 'expired grant must be refused');

    // M-Box offline response.
    unlink($mbox . '/.dzn-mount');
    $r = dzn_gw_curl('POST', $base . '/session', ['Content-Type: application/json'], json_encode(['grant' => dzn_gw_grant($secret, $kid, array_merge($payload, ['jti' => bin2hex(random_bytes(16))]))]));
    dzn_gw_assert($r['status'] === 503, 'offline M-Box must return an accurate temporary-unavailability response');
    file_put_contents($mbox . '/.dzn-mount', 'mbox-test-node');

    // Concurrency limit via the same state file used by the gateway.
    $limiter = new ConcurrencyLimiter(new GatewayConfig(['runtime_dir' => $root . '/run', 'global_concurrency' => 1, 'user_concurrency' => 1]));
    $limiter->acquire('student:22');
    $limitedGrant = dzn_gw_grant($secret, $kid, array_merge($payload, ['jti' => bin2hex(random_bytes(16))]));
    $limitedSession = dzn_gw_curl('POST', $base . '/session', ['Content-Type: application/json'], json_encode(['grant' => $limitedGrant]));
    dzn_gw_assert($limitedSession['status'] === 200, 'session may be created before a stream is opened');
    $r = dzn_gw_curl('GET', $base . (json_decode($limitedSession['body'], true)['stream_url'] ?? '/missing'));
    dzn_gw_assert($r['status'] === 429, 'concurrency limit must refuse a new stream');
    $limiter->release('student:22');

    $log = (string) file_get_contents($root . '/access.jsonl');
    foreach (['allow', 'start', 'complete', 'refuse'] as $event) dzn_gw_assert(str_contains($log, '"event":"' . $event . '"'), 'access log must contain ' . $event);
    dzn_gw_assert(!str_contains($log, $secret) && !str_contains($log, $grant['signature']), 'access log must never contain a raw secret or grant signature');
    $page = dzn_gw_curl('GET', $base . '/');
    dzn_gw_assert($page['status'] === 200 && !str_contains($page['body'], $objectKey), 'gateway page must not disclose the archive object key');
    echo "Playback gateway integration: PASS\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    dzn_gw_cleanup($root);
}
