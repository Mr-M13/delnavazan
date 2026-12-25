<?php
declare(strict_types=1);

/**
 * Temporary forced-command fixture for ORP-INFRA-002.
 *
 * Exercises the repository provisioning script's rendered forced command, no-follow
 * authorized_keys/log/directory handling, every dzn-archive-op operation under a temporary
 * root, rooted rsync delegation and the mode-0600 redacted helper log. No Pi/host contact.
 */
$repo = dirname(__DIR__, 2);
$script = $repo . '/services/infra/mbox-provision.sh';
$helperSource = $repo . '/services/infra/pi-archive-shell.py';
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$read = static fn(string $path): string => (string) file_get_contents($path);
$assert(is_file($script) && is_file($helperSource), 'Pi provisioning script and helper source must exist');

$python = trim((string) shell_exec('command -v python3'));
$assert($python !== '' && $python[0] === '/', 'python3 must resolve to an absolute path');

$tmpBase = realpath(sys_get_temp_dir());
$assert(is_string($tmpBase), 'temporary directory must have a physical path');
$tmp = $tmpBase . '/dzn-pi-provision-' . bin2hex(random_bytes(6));
$archiveRoot = $tmp . '/archive-root';
$marker = $tmp . '/marker';
$installedHelper = $tmp . '/installed/pi-archive-shell.py';
$logPath = $tmp . '/archive-shell.log';
$keyFile = $tmp . '/ssh/authorized_keys';
$fakeRsync = $tmp . '/fake-rsync';
$assert(mkdir($archiveRoot, 0700, true), 'temporary archive root must be created');
$assert(mkdir(dirname($installedHelper), 0700, true), 'temporary helper directory must be created');
$assert(mkdir(dirname($keyFile), 0700, true), 'temporary ssh directory must be created');
$assert(copy($helperSource, $installedHelper) && chmod($installedHelper, 0755), 'temporary helper copy must be installed');
$assert(file_put_contents($marker, "mbox-test-node\n") !== false, 'temporary mount marker must be written');
$assert(file_put_contents($fakeRsync, "#!/bin/sh\nprintf '%s\\n' \"\$PWD\" > \"\$DZN_TEST_RSYNC_RECORD\"\nfor arg in \"\$@\"; do printf '%s\\n' \"\$arg\" >> \"\$DZN_TEST_RSYNC_RECORD\"; done\nexit 0\n") !== false && chmod($fakeRsync, 0755), 'temporary rsync fixture must be installed');

$envBase = [
    'DZN_ARCHIVE_ROOT' => $archiveRoot,
    'DZN_ARCHIVE_MOUNT_MARKER' => $marker,
    'DZN_ARCHIVE_HELPER_PATH' => $installedHelper,
    'DZN_ARCHIVE_PYTHON' => $python,
    'DZN_ARCHIVE_RSYNC_BINARY' => $fakeRsync,
    'DZN_ARCHIVE_LOG' => $logPath,
];
$baseEnv = getenv();
if (!is_array($baseEnv)) { $baseEnv = []; }
$run = static function (string $command, array $env = []) use ($baseEnv): array {
    $process = proc_open(['/bin/sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge($baseEnv, $env));
    if (!is_resource($process)) throw new RuntimeException('test process failed to start');
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
};
$sourceCall = static function (string $call) use ($script): string {
    return 'source ' . escapeshellarg($script) . '; ' . $call;
};
$encodedOp = static function (array $payload): string {
    return 'dzn-archive-op ' . rtrim(strtr(base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
};

try {
    $helperText = $read($helperSource);
    $assert(str_contains($helperText, '"/mnt/mbox/DelnavazanRecordings"'), 'helper default root must align with provisioning and recorder defaults');
    $assert(str_contains($helperText, '"/mnt/mbox/.delnavazan-mount"'), 'helper default marker must align with provisioning');
    $assert(!str_contains($helperText, '/tmp/dzn-archive-shell.log') && !str_contains($helperText, 'CMD='), 'helper must not write raw commands to the retired /tmp log');

    $rendered = $run(escapeshellarg($script) . ' --render-forced-command', $envBase);
    $assert($rendered['code'] === 0, 'provisioning script must render the forced command: ' . $rendered['stderr']);
    $forced = trim($rendered['stdout']);
    $assert(str_contains($forced, 'DZN_ARCHIVE_ROOT=' . $archiveRoot), 'forced command must bind the configured archive root');
    $assert(str_contains($forced, 'DZN_ARCHIVE_MARKER=' . $marker), 'forced command must bind the configured mount marker');
    $assert(str_contains($forced, 'DZN_ARCHIVE_RSYNC_BINARY=' . $fakeRsync), 'forced command must bind the configured rsync binary');
    $assert(str_contains($forced, 'DZN_ARCHIVE_LOG=' . $logPath), 'forced command must bind the private helper log');
    $assert(str_ends_with($forced, $python . ' ' . $installedHelper), 'forced command must invoke the installed repository helper');
    $assert(!str_contains($forced, 'rrsync'), 'forced command must not use the retired rrsync command');

    // No-follow directory/log handling: symlinks and dangling symlinks must be rejected before
    // any metadata or target mutation; regular paths still work.
    $sentinelLog = $tmp . '/sentinel-log';
    file_put_contents($sentinelLog, "SENTINEL-LOG\n");
    chmod($sentinelLog, 0600);
    $linkedLog = $tmp . '/linked-log';
    symlink($sentinelLog, $linkedLog);
    $linkedLogRun = $run('/bin/bash -c ' . escapeshellarg($sourceCall('pi_archive_ensure_log_file ' . escapeshellarg($linkedLog))), $envBase);
    $assert($linkedLogRun['code'] !== 0 && preg_match('/symlink|refusing/i', $linkedLogRun['stderr']) === 1, 'log path symlink must be rejected');
    clearstatcache(true, $sentinelLog);
    $assert($read($sentinelLog) === "SENTINEL-LOG\n" && (fileperms($sentinelLog) & 0777) === 0600 && is_link($linkedLog), 'log symlink rejection must leave the target untouched');
    $danglingLog = $tmp . '/dangling-log';
    symlink($tmp . '/missing-log-target', $danglingLog);
    $danglingRun = $run('/bin/bash -c ' . escapeshellarg($sourceCall('pi_archive_ensure_log_file ' . escapeshellarg($danglingLog))), $envBase);
    $assert($danglingRun['code'] !== 0 && !file_exists($tmp . '/missing-log-target') && is_link($danglingLog), 'dangling log symlink must be rejected without creating its target');
    $newLog = $tmp . '/new-log';
    $newLogRun = $run('/bin/bash -c ' . escapeshellarg($sourceCall('pi_archive_ensure_log_file ' . escapeshellarg($newLog))), $envBase);
    $assert($newLogRun['code'] === 0 && is_file($newLog) && !is_link($newLog) && (fileperms($newLog) & 0777) === 0600, 'regular provisioning log path must be created mode 0600');
    $linkedDir = $tmp . '/linked-dir';
    symlink($archiveRoot, $linkedDir);
    $linkedDirRun = $run('/bin/bash -c ' . escapeshellarg($sourceCall('pi_archive_ensure_dir ' . escapeshellarg($linkedDir) . ' - 0700')), $envBase);
    $assert($linkedDirRun['code'] !== 0 && preg_match('/symlink|refusing/i', $linkedDirRun['stderr']) === 1 && is_link($linkedDir) && is_dir($archiveRoot), 'symlinked provisioning directory must be rejected before metadata changes');
    $newDir = $tmp . '/new-dir';
    $newDirRun = $run('/bin/bash -c ' . escapeshellarg($sourceCall('pi_archive_ensure_dir ' . escapeshellarg($newDir) . ' - 0700')), $envBase);
    $assert($newDirRun['code'] === 0 && is_dir($newDir) && (fileperms($newDir) & 0777) === 0700, 'regular provisioning directory must be created 0700');

    $publicKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestArchiveKey dzn-test@example.invalid';
    $oldLine = 'command="/usr/bin/rrsync -wo ' . $archiveRoot . '",restrict ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOldKey old@example.invalid';
    $unrelated = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIUnrelated unrelated@example.invalid';
    $assert(file_put_contents($keyFile, $oldLine . "\n" . $unrelated . "\n") !== false && chmod($keyFile, 0600), 'authorized_keys fixture must be written');
    $write = $run('/bin/bash -c ' . escapeshellarg($sourceCall('pi_archive_write_authorized_key ' . escapeshellarg($keyFile) . ' ' . escapeshellarg($publicKey) . ' ' . escapeshellarg($forced))), $envBase);
    $assert($write['code'] === 0, 'repository key writer must install the managed archive key: ' . $write['stderr']);
    clearstatcache(true, $keyFile);
    $assert((fileperms($keyFile) & 0777) === 0600, 'authorized_keys must be mode 0600');
    $keyText = $read($keyFile);
    $assert(!str_contains($keyText, 'rrsync'), 'managed key write must remove the retired rrsync line');
    $assert(str_contains($keyText, $unrelated), 'managed key write must preserve unrelated keys');
    $managedLine = 'command="' . $forced . '",restrict ' . $publicKey . ' dzn-archive-managed';
    $assert(substr_count($keyText, 'dzn-archive-managed') === 1 && str_contains($keyText, $managedLine), 'authorized_keys must contain the exact forced-command archive key');
    $validate = $run(escapeshellarg($script) . ' --validate-authorized-keys ' . escapeshellarg($keyFile), $envBase);
    $assert($validate['code'] === 0, 'provisioning script must validate the managed authorized_keys entry: ' . $validate['stderr']);

    $sentinelKeys = $tmp . '/sentinel-keys';
    file_put_contents($sentinelKeys, "SENTINEL-KEY\n");
    chmod($sentinelKeys, 0600);
    $linkedKeys = $tmp . '/ssh/linked-keys';
    symlink($sentinelKeys, $linkedKeys);
    $linkedWrite = $run('/bin/bash -c ' . escapeshellarg($sourceCall('pi_archive_write_authorized_key ' . escapeshellarg($linkedKeys) . ' ' . escapeshellarg($publicKey) . ' ' . escapeshellarg($forced))), $envBase);
    $assert($linkedWrite['code'] !== 0 && preg_match('/symlink|refusing/i', $linkedWrite['stderr']) === 1 && is_link($linkedKeys) && $read($sentinelKeys) === "SENTINEL-KEY\n", 'symlinked authorized_keys must be rejected without reading or mutating its target');
    $sentinelPub = $tmp . '/sentinel-pub';
    file_put_contents($sentinelPub, $publicKey . "\n");
    chmod($sentinelPub, 0600);
    $linkedPub = $tmp . '/ssh/keys.pub';
    symlink($sentinelPub, $linkedPub);
    $linkedPubRun = $run('/bin/bash -c ' . escapeshellarg($sourceCall('pi_archive_read_public_key ' . escapeshellarg($linkedPub))), $envBase);
    $assert($linkedPubRun['code'] !== 0 && preg_match('/symlink|refusing/i', $linkedPubRun['stderr']) === 1 && is_link($linkedPub) && $read($sentinelPub) === $publicKey . "\n", 'symlinked .pub key must be rejected without reading or mutating its target');

    $badRrsync = $tmp . '/ssh/bad-rrsync';
    file_put_contents($badRrsync, $oldLine . "\n");
    chmod($badRrsync, 0600);
    $badRrsyncRun = $run(escapeshellarg($script) . ' --validate-authorized-keys ' . escapeshellarg($badRrsync), $envBase);
    $assert($badRrsyncRun['code'] !== 0 && str_contains($badRrsyncRun['stderr'], 'rrsync'), 'authorized_keys validation must reject a retired rrsync forced command');
    $badForced = $tmp . '/ssh/bad-forced';
    file_put_contents($badForced, 'command="' . str_replace($archiveRoot, '/mnt/mbox/other', $forced) . '",restrict ' . $publicKey . " dzn-archive-managed\n");
    chmod($badForced, 0600);
    $badForcedRun = $run(escapeshellarg($script) . ' --validate-authorized-keys ' . escapeshellarg($badForced), $envBase);
    $assert($badForcedRun['code'] !== 0 && str_contains($badForcedRun['stderr'], 'mismatched'), 'authorized_keys validation must reject a mismatched forced command');
    $wrongMode = $tmp . '/ssh/wrong-mode';
    file_put_contents($wrongMode, $keyText);
    chmod($wrongMode, 0640);
    $wrongModeRun = $run(escapeshellarg($script) . ' --validate-authorized-keys ' . escapeshellarg($wrongMode), $envBase);
    $assert($wrongModeRun['code'] !== 0 && str_contains($wrongModeRun['stderr'], 'mode 0600'), 'authorized_keys validation must reject wrong file mode');
    $duplicate = $tmp . '/ssh/duplicate';
    file_put_contents($duplicate, $managedLine . "\n" . $managedLine . "\n");
    chmod($duplicate, 0600);
    $duplicateRun = $run(escapeshellarg($script) . ' --validate-authorized-keys ' . escapeshellarg($duplicate), $envBase);
    $assert($duplicateRun['code'] !== 0 && str_contains($duplicateRun['stderr'], 'exactly one managed'), 'authorized_keys validation must reject duplicate managed lines');
    $missing = $tmp . '/ssh/missing';
    file_put_contents($missing, $unrelated . "\n");
    chmod($missing, 0600);
    $missingRun = $run(escapeshellarg($script) . ' --validate-authorized-keys ' . escapeshellarg($missing), $envBase);
    $assert($missingRun['code'] !== 0 && str_contains($missingRun['stderr'], 'exactly one managed'), 'authorized_keys validation must reject missing managed line');

    $runForced = static function (string $original, array $extraEnv = []) use ($forced, $baseEnv): array {
        $process = proc_open(['/bin/sh', '-c', $forced], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge($baseEnv, ['SSH_ORIGINAL_COMMAND' => $original], $extraEnv));
        if (!is_resource($process)) throw new RuntimeException('forced command failed to start');
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    };

    $identityEncoded = $encodedOp(['op' => 'identity']);
    $identity = $runForced($identityEncoded);
    $identityJson = json_decode(trim($identity['stdout']), true);
    $assert($identity['code'] === 0 && is_array($identityJson) && ($identityJson['mounted'] ?? false) === true && ($identityJson['identity'] ?? '') === 'mbox-test-node', 'forced helper identity operation must verify the marker');
    $lesson = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    $uid = '01ARZ3NDEKTSV4RRFFQ69G5FAW';
    $dirKey = $lesson . '/' . $uid . '/1';
    $mkdir = $runForced($encodedOp(['op' => 'mkdir', 'path' => $dirKey]));
    $assert($mkdir['code'] === 0 && is_dir($archiveRoot . '/' . $dirKey), 'forced helper mkdir operation must create the directory under the configured root');
    $content = 'temporary-pi-archive-content';
    $sha = hash('sha256', $content);
    $bytes = strlen($content);
    $tempKey = $dirKey . '/' . $sha . '.mp4.part';
    $finalKey = $dirKey . '/' . $sha . '.mp4';
    $assert(file_put_contents($archiveRoot . '/' . $tempKey, $content) === $bytes, 'temporary transfer file must be written');
    $commit = $runForced($encodedOp(['op' => 'commit', 'temporary' => $tempKey, 'final' => $finalKey, 'sha256' => $sha, 'bytes' => $bytes]));
    $commitJson = json_decode(trim($commit['stdout']), true);
    $assert($commit['code'] === 0 && is_array($commitJson) && ($commitJson['ok'] ?? false) === true && is_file($archiveRoot . '/' . $finalKey), 'forced helper commit operation must atomically commit the verified file');
    $receipt = (string) ($commitJson['receipt'] ?? '');
    $probe = $runForced($encodedOp(['op' => 'probe', 'path' => $finalKey]));
    $probeJson = json_decode(trim($probe['stdout']), true);
    $assert($probe['code'] === 0 && is_array($probeJson) && ($probeJson['exists'] ?? false) === true && ($probeJson['sha256'] ?? '') === $sha, 'forced helper probe operation must verify the committed object');
    $verify = $runForced($encodedOp(['op' => 'verify', 'path' => $finalKey, 'sha256' => $sha, 'bytes' => $bytes]));
    $assert($verify['code'] === 0 && (json_decode(trim($verify['stdout']), true)['ok'] ?? false) === true, 'forced helper verify operation must confirm digest and bytes');
    $delete = $runForced($encodedOp(['op' => 'delete_v2', 'path' => $finalKey, 'deadline' => time() + 60, 'sha256' => $sha, 'bytes' => $bytes, 'receipt' => $receipt]));
    $deleteJson = json_decode(trim($delete['stdout']), true);
    $assert($delete['code'] === 0 && is_array($deleteJson) && ($deleteJson['ok'] ?? false) === true && !is_file($archiveRoot . '/' . $finalKey), 'forced helper delete_v2 operation must remove the identity-verified object');
    $absent = $runForced($encodedOp(['op' => 'probe', 'path' => $finalKey]));
    $assert($absent['code'] === 0 && (json_decode(trim($absent['stdout']), true)['exists'] ?? true) === false, 'forced helper probe must confirm absence after delete');

    $rsyncRecord = $tmp . '/rsync-record';
    $rsync = $runForced('rsync --server -logDtpre.iLsfxC . ' . $tempKey, ['DZN_TEST_RSYNC_RECORD' => $rsyncRecord]);
    $assert($rsync['code'] === 0 && is_file($rsyncRecord), 'forced helper rsync mode must delegate under the configured root');
    $rsyncLines = file($rsyncRecord, FILE_IGNORE_NEW_LINES);
    $assert(is_array($rsyncLines) && ($rsyncLines[0] ?? '') === realpath($archiveRoot) && in_array($tempKey, $rsyncLines, true), 'forced helper rsync must run with cwd at the archive root and preserve relative arguments');
    $refused = $runForced('rsync --server . /etc/passwd', ['DZN_TEST_RSYNC_RECORD' => $rsyncRecord . '.refused']);
    $assert($refused['code'] === 2 && str_contains($refused['stderr'], 'archive rsync path refused') && !is_file($rsyncRecord . '.refused'), 'forced helper rsync must refuse absolute paths before delegation');
    $opRefused = $runForced($encodedOp(['op' => 'probe', 'path' => '../escape']));
    $assert($opRefused['code'] !== 0 && str_contains($opRefused['stderr'], 'archive_path_invalid'), 'forced helper must reject path traversal');
    $unknown = $runForced('not-a-valid-command');
    $assert($unknown['code'] === 2 && str_contains($unknown['stderr'], 'archive operation refused'), 'forced helper must refuse unknown commands');

    clearstatcache(true, $logPath);
    $assert(is_file($logPath) && (fileperms($logPath) & 0777) === 0600, 'helper operation log must exist with mode 0600');
    $log = $read($logPath);
    foreach (['identity', 'mkdir', 'commit', 'probe', 'verify', 'delete_v2', 'rsync', 'refused'] as $kind) {
        $assert(str_contains($log, ' ' . $kind . "\n"), 'helper log must contain the redacted operation label: ' . $kind);
    }
    foreach ([$identityEncoded, $encodedOp(['op' => 'commit', 'temporary' => $tempKey, 'final' => $finalKey, 'sha256' => $sha, 'bytes' => $bytes]), $archiveRoot, $tempKey, $fakeRsync, 'DZN_ARCHIVE_ROOT'] as $sensitive) {
        $assert(!str_contains($log, $sensitive), 'helper log must not contain raw commands, payloads, paths or environment bindings');
    }
    echo "Pi archive provisioning, forced-command fixture, authorized_keys and redacted log: PASS\n";
} finally {
    $remove = static function (string $path) use (&$remove): void {
        if (is_link($path) || is_file($path)) { @unlink($path); return; }
        if (!is_dir($path)) { return; }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') { continue; }
            $remove($path . '/' . $entry);
        }
        @rmdir($path);
    };
    $remove($tmp);
}
