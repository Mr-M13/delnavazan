<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Delnavazan\Recorder\Archive\ArchivePort;
use Delnavazan\Recorder\Archive\LocalArchiveAdapter;
use Delnavazan\Recorder\Archive\RsyncArchiveAdapter;
use Delnavazan\Recorder\Database;
use Delnavazan\Recorder\Media\MediaVerifier;
use Delnavazan\Recorder\Provider\FakeEgress;
use Delnavazan\Recorder\Repository;
use Delnavazan\Recorder\Signer;
use Delnavazan\Recorder\Storage\StorageLayout;
use Delnavazan\Recorder\Support;
use Delnavazan\Recorder\SystemClock;
use Delnavazan\Recorder\Worker;

final class CorruptingArchive implements ArchivePort {
    public function __construct(private LocalArchiveAdapter $inner, private string $root) {}
    public function identity(): array { return $this->inner->identity(); }
    public function objectKey(string $lessonUid, string $recordingUid, int $contentVersion, string $sha256): string { return $this->inner->objectKey($lessonUid, $recordingUid, $contentVersion, $sha256); }
    public function transfer(string $sourcePath, string $objectKey, string $expectedSha256, string $temporaryKey): array {
        $result = $this->inner->transfer($sourcePath, $objectKey, $expectedSha256, $temporaryKey);
        file_put_contents($this->root . '/' . $objectKey, 'tampered-after-transfer', LOCK_EX);
        return $result;
    }
    public function verify(string $objectKey, string $expectedSha256, int $expectedBytes): array { return $this->inner->verify($objectKey, $expectedSha256, $expectedBytes); }
    public function exists(string $objectKey): bool { return $this->inner->exists($objectKey); }
    public function delete(string $objectKey, int $deadline = 0, string $expectedSha256 = '', int $expectedBytes = 0, string $expectedIdentity = ''): array { return $this->inner->delete($objectKey, $deadline, $expectedSha256, $expectedBytes, $expectedIdentity); }
}

final class PostgresMigrationProbePdo extends PDO {
    public array $log = [];
    public function __construct() { parent::__construct('sqlite::memory:'); }
    public function exec(string $statement): int|false { $this->log[] = ['exec', $statement]; return 0; }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $this->log[] = ['query', $query];
        return parent::query('SELECT 1');
    }
}

final class StepClock implements \Delnavazan\Recorder\Clock {
    public int $calls = 0;
    public function __construct(private int $start, private int $threshold, private int $advance) {}
    public function now(): int {
        $this->calls++;
        return $this->start + ($this->calls >= $this->threshold ? $this->advance : 0);
    }
}

function dzn_worker_with_archive($config, $repo, $storage, $egress, ArchivePort $archive, $client): Worker {
    return new Worker($config, $repo, $storage, $egress, $archive, new MediaVerifier(), new SystemClock(), $client);
}
function dzn_unlock(string $table, $db, string $recordingUid): void {
    $db->execute('UPDATE ' . $table . " SET available_at=?,state=CASE WHEN state IN ('leased','held') THEN 'pending' ELSE state END,lease_token_digest=NULL,lease_expires_at=NULL WHERE recording_uid=?", [$db->now(), $recordingUid]);
}
function dzn_assert_true(bool $ok, string $message): void { dzn_assert($ok, $message); }

echo "Recorder/archiver resilience: start\n";

// 1. Duplicate command replay and conflicting digest.
$root = dzn_tmp('duplicate');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid(); $payload = dzn_start_payload($uid);
    dzn_command($client, 'start', $payload, hash('sha256', 'dup-key'), 'recording_requested');
    dzn_command($client, 'start', $payload, hash('sha256', 'dup-key'), 'recording_requested');
    $egress = new FakeEgress(3000);
    $worker = dzn_worker($config, $repo, $storage, $egress, new LocalArchiveAdapter($config), $client);
    dzn_assert_true($worker->pullCommands() === 2, 'both envelopes must be accepted (exact replay is idempotent)');
    dzn_assert_true((int) $db->scalar('SELECT COUNT(*) FROM service_inbox') === 1, 'duplicate command key must not duplicate inbox work');
    $worker->runOnce(false);
    dzn_assert_true($egress->startCalls === 1, 'duplicate command must start Egress once');
    $first = $worker->runOnce(false, true);
    $second = $worker->runOnce(false, true);
    dzn_assert_true((int) $db->scalar('SELECT COUNT(*) FROM recording_jobs') === 1, 'duplicate worker execution must not create a second job');
    dzn_assert_true($second['inbox_completed'] === 0, 'completed inbox work must not run again');

    // Conflicting digest for the same idempotency key is refused.
    $conflictRoot = dzn_tmp('conflict');
    try {
        [$c2, $d2, $r2, $s2, $cl2] = dzn_environment($conflictRoot);
        $uid2 = Support::uid();
        dzn_command($cl2, 'start', dzn_start_payload($uid2), hash('sha256', 'conflict-key'), 'recording_requested');
        dzn_command($cl2, 'start', dzn_start_payload($uid2, ['scheduled_duration_seconds' => 9]), hash('sha256', 'conflict-key'), 'recording_requested');
        $w2 = dzn_worker($c2, $r2, $s2, new FakeEgress(), new LocalArchiveAdapter($c2), $cl2);
        $refused = false;
        try { $w2->pullCommands(); } catch (Throwable $e) { $refused = $e->getMessage() === 'recording_command_payload_digest_conflict'; }
        dzn_assert_true($refused, 'same idempotency key with a different digest must be refused');
    } finally { dzn_cleanup($conflictRoot); }
    echo "Duplicate/conflict: PASS\n";
} finally { dzn_cleanup($root); }

// 2. Egress crash and restart recovery.
$root = dzn_tmp('egress-crash');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'crash-start'), 'recording_requested');
    $crash = new FakeEgress(); $crash->crashOnStart = true;
    $worker = dzn_worker($config, $repo, $storage, $crash, new LocalArchiveAdapter($config), $client);
    $first = $worker->runOnce(true);
    dzn_assert_true($first['inbox_failed'] === 1, 'Egress crash must leave retryable inbox work');
    dzn_assert_true($crash->startCalls >= 1, 'crashed Egress attempt must be recorded');
    $db->execute("UPDATE service_inbox SET available_at=?", [$db->now()]);
    $healthy = new FakeEgress(3000);
    $worker2 = dzn_worker($config, $repo, $storage, $healthy, new LocalArchiveAdapter($config), $client);
    $second = $worker2->runOnce(false);
    dzn_assert_true($second['inbox_completed'] === 1, 'restart must recover the pending command');
    dzn_assert_true(($repo->job($uid)['state'] ?? '') === 'archived_vps_deleted', 'restart must complete verification, archive and deletion');
    $transfer = (array) $db->fetch('SELECT * FROM transfer_jobs WHERE recording_uid=?', [$uid]);
    $deletion = (array) $db->fetch('SELECT * FROM deletion_jobs WHERE recording_uid=?', [$uid]);
    dzn_assert_true(($transfer['state'] ?? '') === 'archived', 'claimed transfer must be marked archived, not left leased');
    dzn_assert_true(($deletion['state'] ?? '') === 'completed', 'claimed deletion must be marked completed, not left leased');
    echo "Egress crash/restart: PASS\n";
} finally { dzn_cleanup($root); }

// 2b. Crash after unlink must reconcile the durable deletion row instead of leaving it leased.
$root = dzn_tmp('deletion-reconcile');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'deletion-reconcile-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true); // complete capture + archive, skip deletion
    $job = (array) $repo->job($uid);
    $asset = (array) $repo->asset($uid, 1);
    dzn_assert_true(($job['state'] ?? '') === 'archived', 'archive must complete before the deletion crash simulation');
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    dzn_assert_true(is_file($source), 'source must exist before the simulated crash');
    unlink($source); // simulate crash after unlink(), before the bookkeeping update
    $now = $db->now();
    $db->execute('UPDATE recording_jobs SET state=?,version=version+1,updated_at=? WHERE recording_uid=?', ['archived_vps_deleted', $now, $uid]);
    $repo->outboxEnqueue('source_deleted', $uid, 1, ['event' => 'source_deleted', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'source-deleted-' . $uid)], hash('sha256', 'source-deleted-' . $uid));
    $db->execute('UPDATE deletion_jobs SET state=?,available_at=?,lease_token_digest=NULL,lease_expires_at=NULL WHERE recording_uid=?', ['pending', $now, $uid]);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false);
    $deletion = (array) $db->fetch('SELECT * FROM deletion_jobs WHERE recording_uid=?', [$uid]);
    dzn_assert_true($stats['deletions'] === 1, 'reconciliation must complete the deletion row');
    dzn_assert_true(($deletion['state'] ?? '') === 'completed', 'reconciled deletion must not remain leased');
    dzn_assert_true(str_contains((string) ($deletion['deletion_receipt'] ?? ''), 'source_missing=1'), 'reconciled receipt must record the missing source');
    dzn_assert_true(!is_file($source), 'the VPS source must remain deleted');
    echo "Deletion crash reconciliation: PASS\n";
} finally { dzn_cleanup($root); }

// 3. Pi offline keeps the complete VPS copy, then reconnect resumes.
$root = dzn_tmp('offline');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid(); $sha = null;
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'offline-start'), 'recording_requested');
    unlink($config->get('archive_mount_marker'));
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $first = $worker->runOnce(true);
    dzn_assert_true($first['transfer_failures'] >= 1, 'offline Pi must record a transfer failure');
    $asset = $repo->asset($uid, 1);
    dzn_assert_true($asset !== null && (string) $asset['state'] === 'verified', 'source must remain verified while archive is offline');
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    dzn_assert_true(is_file($source), 'complete VPS copy must be retained');
    dzn_assert_true($repo->deletion($uid, 1) === null, 'VPS deletion must not be queued before archive verification');
    file_put_contents($config->get('archive_mount_marker'), 'mbox-test-node');
    dzn_unlock('transfer_jobs', $db, $uid);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $second = $worker2->runOnce(false);
    dzn_assert_true($second['transfers'] === 1 && $second['deletions'] === 1, 'reconnect must transfer, confirm and delete');
    dzn_assert_true(!is_file($source), 'source is deleted only after successful reconnect');
    echo "Pi offline/reconnect: PASS\n";
} finally { dzn_cleanup($root); }

// 4. Mid-transfer disconnect and safe resume.
$root = dzn_tmp('resume');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'resume-start'), 'recording_requested');
    $failing = new LocalArchiveAdapter($config, 1024);
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), $failing, $client);
    $first = $worker->runOnce(true);
    dzn_assert_true($first['transfer_failures'] >= 1, 'interrupted transfer must be recorded');
    $asset = $repo->asset($uid, 1);
    dzn_assert_true($asset !== null && is_file($storage->readyPath($uid, 1, (string) $asset['sha256'])), 'source must survive an interrupted transfer');
    $transfer = $repo->transfer($uid, 1);
    $temp = $config->get('archive_root') . '/' . $transfer['destination_temp_key'];
    dzn_assert_true(is_file($temp) && filesize($temp) > 0, 'partial destination must be retained for resume');
    dzn_unlock('transfer_jobs', $db, $uid);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $second = $worker2->runOnce(false);
    dzn_assert_true($second['transfers'] === 1 && $second['deletions'] === 1, 'safe resume must complete archive and deletion');
    dzn_assert_true((int) $db->scalar('SELECT COUNT(*) FROM transfer_attempts') >= 2, 'both transfer attempts must be recorded');
    echo "Mid-transfer resume: PASS\n";
} finally { dzn_cleanup($root); }

// 5. Checksum mismatch prevents archival confirmation and deletion.
$root = dzn_tmp('mismatch');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'mismatch-start'), 'recording_requested');
    $worker = dzn_worker_with_archive($config, $repo, $storage, new FakeEgress(3000), new CorruptingArchive(new LocalArchiveAdapter($config), $config->get('archive_root')), $client);
    $stats = $worker->runOnce(true);
    dzn_assert_true($stats['transfer_failures'] >= 1, 'corrupt destination must fail verification');
    dzn_assert_true($repo->confirmationFor($uid, 1) === null, 'no confirmation may be written for a corrupt archive');
    dzn_assert_true($repo->deletion($uid, 1) === null, 'corrupt archive must not queue VPS deletion');
    $asset = $repo->asset($uid, 1);
    dzn_assert_true($asset !== null && is_file($storage->readyPath($uid, 1, (string) $asset['sha256'])), 'VPS source must be retained on checksum mismatch');
    echo "Checksum mismatch blocks deletion: PASS\n";
} finally { dzn_cleanup($root); }

// 6. Legal hold blocks deletion until released; request path cannot influence it.
$root = dzn_tmp('hold');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'hold-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    dzn_assert_true(is_file($source), 'source must exist before legal-hold test');
    $job = $repo->job($uid);
    $repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'active']);
    $malicious = $config->get('recording_root') . '/outside-target.mp4';
    file_put_contents($malicious, 'must-not-be-deleted');
    // A hostile path in a signed command is ignored; the worker derives the source path from IDs.
    $command = ['command_id' => 9, 'command_type' => 'source_deletion', 'recording_id' => 1, 'recording_uid' => $uid, 'content_version' => 1, 'expected_state' => null, 'idempotency_key' => hash('sha256', 'hold-delete'), 'payload_digest' => Support::payloadDigest(['recording_uid' => $uid, 'content_version' => 1, 'path' => '../../outside-target.mp4']), 'lease_token' => bin2hex(random_bytes(16)), 'payload' => ['recording_uid' => $uid, 'content_version' => 1, 'path' => '../../outside-target.mp4']];
    $client->commands = [Signer::sign($command, str_repeat('s', 64), 'test-recorder-v1', 'recording-service-command', time(), 300)];
    $worker->runOnce(true, false);
    dzn_assert_true(is_file($source), 'legal hold must block VPS deletion');
    dzn_assert_true(is_file($malicious), 'request-supplied path must never influence deletion');
    $job = $repo->job($uid);
    $repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'none']);
    dzn_unlock('deletion_jobs', $db, $uid);
    // WordPress independently refuses deletion while its own legal hold is active.
    $client->deletionAuthorised = false; $client->deletionReason = 'legal_hold_active';
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(false, false);
    dzn_assert_true(is_file($source), 'WordPress legal-hold refusal must retain the source even after the local hold clears');
    $client->deletionAuthorised = true; $client->deletionReason = 'authorised';
    dzn_unlock('deletion_jobs', $db, $uid);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    dzn_assert_true(!is_file($source), 'after both holds release the derived source is deleted');
    dzn_assert_true(is_file($malicious), 'the unrelated path remains untouched');
    echo "Legal hold/path injection: PASS\n";
} finally { dzn_cleanup($root); }

// 6a. Withdrawal disposition can delete the archive after the VPS source is already gone.
$root = dzn_tmp('withdraw-archive');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'withdraw-archive-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $confirmation = $repo->confirmationFor($uid, 1);
    $archivePath = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    dzn_assert_true(is_file($archivePath), 'archive object must exist before withdrawal');
    @unlink($source);
    $sourceOnlyJob = $repo->job($uid);
    dzn_assert_true($repo->jobUpdate($uid, (int) $sourceOnlyJob['version'], ['state' => 'archived_vps_deleted']), 'legacy source deletion evidence fixture must apply');
    $repo->deletionCreate($uid, 1, true);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    dzn_assert_true($stats['deletions'] === 1, 'archived-only withdrawal deletion must complete');
    dzn_assert_true(!is_file($archivePath), 'withdrawal must delete the archived object');
    dzn_assert_true(($repo->job($uid)['state'] ?? '') === 'archived_vps_deleted', 'withdrawal deletion must reach archived_vps_deleted');
    echo "Withdrawal archive deletion: PASS\n";
} finally { dzn_cleanup($root); }

// 6b. Pi capacity threshold refuses transfer without deleting the VPS source.
$root = dzn_tmp('mbox-full');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root, ['archive_min_free_bytes' => PHP_INT_MAX]);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'mbox-full-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker->runOnce(true);
    dzn_assert_true($stats['transfer_failures'] >= 1, 'Pi capacity threshold must refuse transfer');
    $asset = $repo->asset($uid, 1);
    dzn_assert_true($asset !== null && is_file($storage->readyPath($uid, 1, (string) $asset['sha256'])), 'VPS source must be retained when Pi is full');
    dzn_assert_true($repo->confirmationFor($uid, 1) === null && $repo->deletion($uid, 1) === null, 'full Pi must not produce a confirmation or deletion job');
    echo "Pi capacity threshold: PASS\n";
} finally { dzn_cleanup($root); }

// 6c. Host pressure admission refuses capture before Egress starts.
$root = dzn_tmp('host-pressure');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root, ['max_load_per_cpu' => 0.05]);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'host-pressure-start'), 'recording_requested');
    $egress = new FakeEgress();
    $worker = dzn_worker($config, $repo, $storage, $egress, new LocalArchiveAdapter($config), $client);
    $stats = $worker->runOnce(true);
    dzn_assert_true($stats['inbox_failed'] === 1 && $egress->startCalls === 0, 'host pressure must refuse capture before Egress');
    dzn_assert_true($repo->job($uid) === null, 'host-pressure refusal must not create a job');
    echo "Host pressure admission: PASS\n";
} finally { dzn_cleanup($root); }

// 6d. Local emergency stop file refuses capture even if WordPress keeps sending commands.
$root = dzn_tmp('emergency-stop');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    file_put_contents((string) $config->get('emergency_stop_file'), "operator stop\n");
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'emergency-stop-start'), 'recording_requested');
    $egress = new FakeEgress();
    $worker = dzn_worker($config, $repo, $storage, $egress, new LocalArchiveAdapter($config), $client);
    $stats = $worker->runOnce(true);
    dzn_assert_true($stats['inbox_failed'] === 1 && $egress->startCalls === 0, 'emergency stop must refuse capture before Egress');
    dzn_assert_true($repo->job($uid) === null, 'emergency-stop refusal must not create a job');
    $health = $worker->health();
    dzn_assert_true(($health['emergency_stop_active'] ?? false) === true, 'health must expose the emergency stop');
    dzn_assert_true(isset($health['queue_states']['deletion_jobs']), 'health must expose per-state queue depth');
    unlink((string) $config->get('emergency_stop_file'));
    echo "Emergency stop file: PASS\n";
} finally { dzn_cleanup($root); }

// 7. Storage threshold refuses new capture.
$root = dzn_tmp('threshold');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root, ['min_free_bytes' => PHP_INT_MAX]);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'threshold-start'), 'recording_requested');
    $egress = new FakeEgress();
    $worker = dzn_worker($config, $repo, $storage, $egress, new LocalArchiveAdapter($config), $client);
    $stats = $worker->runOnce(true);
    dzn_assert_true($stats['inbox_failed'] === 1, 'storage threshold must refuse the job');
    dzn_assert_true($egress->startCalls === 0, 'refused job must never start Egress');
    dzn_assert_true($repo->job($uid) === null, 'refused job must not create a recording job');
    echo "Storage threshold: PASS\n";
} finally { dzn_cleanup($root); }

// 8. Duplicate provider events and outbox digest conflicts.
$root = dzn_tmp('provider-events');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    $first = $repo->providerEventStore($uid, 'EG_1', 'egress_completed', hash('sha256', 'event-key'), ['status' => 'complete']);
    $second = $repo->providerEventStore($uid, 'EG_1', 'egress_completed', hash('sha256', 'event-key'), ['status' => 'complete']);
    dzn_assert_true((int) $first['id'] === (int) $second['id'], 'exact provider replay must be idempotent');
    $refused = false;
    try { $repo->providerEventStore($uid, 'EG_1', 'egress_completed', hash('sha256', 'event-key'), ['status' => 'failed']); } catch (Throwable $e) { $refused = $e->getMessage() === 'provider_event_payload_digest_conflict'; }
    dzn_assert_true($refused, 'provider replay with different payload must be refused');
    echo "Provider event replay/conflict: PASS\n";
} finally { dzn_cleanup($root); }

// 8b. Expired lease takeover after a simulated worker crash.
$root = dzn_tmp('lease-recovery');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'lease-recovery-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->pullCommands();
    $claimed = $repo->inboxClaim(1);
    dzn_assert_true(count($claimed) === 1, 'first worker must lease the command');
    $db->execute("UPDATE service_inbox SET lease_expires_at='2000-01-01 00:00:00' WHERE id=?", [(int) $claimed[0]['id']]);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, true);
    dzn_assert_true((int) ($stats['leases_recovered']['service_inbox'] ?? 0) === 1, 'expired lease must be recovered');
    dzn_assert_true($stats['inbox_completed'] === 1 && $repo->job($uid) !== null, 'restarted worker must continue the leased command');
    echo "Expired lease takeover: PASS\n";
} finally { dzn_cleanup($root); }

// 9. Lease concurrency: parallel claimers must never claim the same row.
$root = dzn_tmp('concurrency');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    for ($i = 0; $i < 20; $i++) {
        $uid = Support::uid();
        $payload = ['command_id' => $i + 1, 'command_type' => 'reconcile', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'lease-' . $i), 'payload_digest' => Support::payloadDigest(['recording_uid' => $uid]), 'payload' => ['recording_uid' => $uid, 'content_version' => 1]];
        $envelope = Signer::sign($payload, str_repeat('s', 64), 'test-recorder-v1', 'recording-service-command', time(), 300);
        $repo->inboxStore($envelope, $payload);
    }
    $outputs = [];
    $processes = [];
    for ($i = 0; $i < 4; $i++) {
        $out = $root . '/claim-' . $i . '.jsonl';
        $outputs[] = $out;
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/claim-worker.php') . ' ' . escapeshellarg($config->get('database_dsn')) . ' ' . escapeshellarg($out) . ' 5';
        $processes[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
    }
    foreach ($processes as $process) proc_close($process);
    $ids = [];
    foreach ($outputs as $out) foreach (file($out, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) { $row = json_decode($line, true); if (is_array($row) && isset($row['id'])) $ids[] = (int) $row['id']; }
    dzn_assert_true(count($ids) === 20, 'four workers must claim exactly twenty leases');
    dzn_assert_true(count(array_unique($ids)) === 20, 'no inbox row may be claimed twice');

    // Concurrent transfer workers must also claim distinct jobs.
    for ($i = 0; $i < 20; $i++) {
        $uid = Support::uid();
        $repo->transferCreate($uid, 1, 'L/' . $uid . '/1/' . hash('sha256', 'k' . $i) . '.mp4', 'L/' . $uid . '/1/part');
    }
    $transferOutputs = []; $transferProcesses = [];
    for ($i = 0; $i < 4; $i++) {
        $out = $root . '/transfer-claim-' . $i . '.jsonl'; $transferOutputs[] = $out;
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/claim-worker.php') . ' ' . escapeshellarg($config->get('database_dsn')) . ' ' . escapeshellarg($out) . ' 5 transfer_jobs';
        $transferProcesses[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
    }
    foreach ($transferProcesses as $process) proc_close($process);
    $transferIds = [];
    foreach ($transferOutputs as $out) foreach (file($out, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) { $row = json_decode($line, true); if (is_array($row) && isset($row['id'])) $transferIds[] = (int) $row['id']; }
    dzn_assert_true(count($transferIds) === 20 && count(array_unique($transferIds)) === 20, 'concurrent transfer workers must claim distinct jobs');
    echo "Concurrent lease claim: PASS\n";
} finally { dzn_cleanup($root); }

// 10. Recorder legal-hold transitions are fenced by their authoritative WordPress recording version.
$root = dzn_tmp('hold-order');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    $repo->jobCreate(dzn_start_payload($uid));
    dzn_command($client, 'reconcile', ['recording_uid' => $uid, 'content_version' => 1, 'legal_hold_state' => 'none', 'recording_version' => 6], hash('sha256', 'hold-order-release'), null);
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $job = $repo->job($uid);
    dzn_assert_true(($job['legal_hold_state'] ?? '') === 'none' && (int) ($job['legal_hold_version'] ?? -1) === 6, 'newer release hold transition must be recorded');
    dzn_command($client, 'reconcile', ['recording_uid' => $uid, 'content_version' => 1, 'legal_hold_state' => 'active', 'recording_version' => 5], hash('sha256', 'hold-order-active'), null);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(true, true);
    $job = $repo->job($uid);
    dzn_assert_true(($job['legal_hold_state'] ?? '') === 'none' && (int) ($job['legal_hold_version'] ?? -1) === 6, 'delayed older hold command must not overwrite newer release');
    dzn_assert_true(($stats['inbox_completed'] ?? 0) === 1, 'stale older hold command must complete without applying');
    dzn_command($client, 'reconcile', ['recording_uid' => $uid, 'content_version' => 1, 'legal_hold_state' => 'active'], hash('sha256', 'hold-order-unversioned'), null);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(true, true);
    $job = $repo->job($uid);
    dzn_assert_true(($job['legal_hold_state'] ?? '') === 'none' && (int) ($job['legal_hold_version'] ?? -1) === 6, 'mixed-version unversioned hold command must not overwrite versioned state');
    echo "Legal hold ordering/mixed-version: PASS\n";
} finally { dzn_cleanup($root); }

// 11. Held deletion work is paused without spending attempts and resumes on a newer release.
$root = dzn_tmp('hold-deletion');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    $job = $repo->jobCreate(dzn_start_payload($uid));
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['state' => 'archived', 'legal_hold_state' => 'active', 'legal_hold_version' => 5]), 'held job fixture must update');
    $deletion = $repo->deletionCreate($uid, 1, false);
    $db->execute("UPDATE deletion_jobs SET state='failed', attempts=8, max_attempts=8, last_error=? WHERE id=?", ['recording_legal_hold_active', (int) $deletion['id']]);
    dzn_command($client, 'source_deletion', ['recording_uid' => $uid, 'content_version' => 1, 'legal_hold_state' => 'none', 'recording_version' => 6], hash('sha256', 'hold-deletion-release'), null);
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $job = $repo->job($uid);
    $deletion = $repo->deletion($uid, 1);
    dzn_assert_true(($job['legal_hold_state'] ?? '') === 'none' && (int) ($job['legal_hold_version'] ?? -1) === 6, 'release command must update the held job state and version');
    dzn_assert_true(($deletion['state'] ?? '') === 'pending' && (int) ($deletion['attempts'] ?? -1) === 0, 'release after retry exhaustion must reopen failed deletion work');
    $db->execute("UPDATE deletion_jobs SET state='pending', attempts=3, available_at=? WHERE recording_uid=?", [$db->now(), $uid]);
    dzn_command($client, 'reconcile', ['recording_uid' => $uid, 'content_version' => 1, 'legal_hold_state' => 'active', 'recording_version' => 7], hash('sha256', 'hold-deletion-active'), null);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(true, true);
    $job = $repo->job($uid);
    dzn_assert_true(($job['legal_hold_state'] ?? '') === 'active' && (int) ($job['legal_hold_version'] ?? -1) === 7, 'newer hold transition must apply at the recorder');
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker3->runOnce(false, false);
    $deletion = $repo->deletion($uid, 1);
    dzn_assert_true(((int) ($stats['deletions_parked'] ?? 0) + (int) ($stats['deletions_paused'] ?? 0)) === 1 && ($stats['deletion_failures'] ?? 0) === 0, 'held deletion must park/pause without counting a failure');
    dzn_assert_true(($deletion['state'] ?? '') === 'held' && (int) ($deletion['attempts'] ?? -1) === 3 && ($deletion['last_error'] ?? '') === 'recording_legal_hold_active', 'held deletion must be parked with its prior attempt count');
    dzn_command($client, 'source_deletion', ['recording_uid' => $uid, 'content_version' => 1, 'legal_hold_state' => 'none', 'recording_version' => 8], hash('sha256', 'hold-deletion-release-2'), null);
    $worker4 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker4->runOnce(true, true);
    $job = $repo->job($uid);
    $deletion = $repo->deletion($uid, 1);
    dzn_assert_true(($job['legal_hold_state'] ?? '') === 'none' && (int) ($job['legal_hold_version'] ?? -1) === 8, 'second release must apply at the recorder');
    dzn_assert_true(($deletion['state'] ?? '') === 'pending' && (int) ($deletion['attempts'] ?? -1) === 0 && (string) ($deletion['last_error'] ?? '') === '', 'second release must resume and reset the paused deletion work');
    echo "Legal hold deletion pause/resume: PASS\n";
} finally { dzn_cleanup($root); }

// 12. A transient transfer_started callback failure still allows the full archive sequence to recover.
$root = dzn_tmp('archive-retry');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $client->failNextCallbackEvent = 'transfer_started';
    $client->enforceArchiveOrder = true;
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'archive-retry-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $first = $worker->runOnce(true, true);
    dzn_assert_true(($first['outbox_failed'] ?? 0) >= 1, 'failed transfer_started callback must stay in the outbox for retry');
    $db->execute('UPDATE service_outbox SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(false, true);
    foreach (['transfer_started', 'transfer_verified', 'archive_confirmed'] as $event) {
        $row = (array) $db->fetch('SELECT * FROM service_outbox WHERE event_type=? AND recording_uid=? ORDER BY id DESC LIMIT 1', [$event, $uid]);
        dzn_assert_true(($row['state'] ?? '') === 'sent', 'archive sequence callback ' . $event . ' must be delivered after retry');
    }
    $db->execute('UPDATE service_outbox SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    $job = $repo->job($uid);
    dzn_assert_true(($job['state'] ?? '') === 'archived_vps_deleted', 'full archive sequence must recover after transfer_started transport failure');
    $seen = $client->seenCallbackEvents;
    $order = [];
    foreach (['transfer_started', 'transfer_verified', 'archive_confirmed', 'source_deleted'] as $event) {
        $index = array_search($event, $seen, true);
        dzn_assert_true($index !== false, 'archive sequence callback ' . $event . ' must be delivered');
        $order[] = $index;
    }
    dzn_assert_true($order === array_values(array_unique($order)) && $order[0] < $order[1] && $order[1] < $order[2] && $order[2] < $order[3], 'archive callbacks must recover in prerequisite order');
    echo "Transfer callback retry/archive recovery: PASS\n";
} finally { dzn_cleanup($root); }

// 13. Ten older held deletion rows cannot starve eligible deletion work.
$root = dzn_tmp('held-queue');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    for ($i = 0; $i < 10; $i++) {
        $heldUid = Support::uid();
        $repo->jobCreate(dzn_start_payload($heldUid));
        $heldJob = $repo->job($heldUid);
        dzn_assert_true($repo->jobUpdate($heldUid, (int) $heldJob['version'], ['state' => 'archived', 'legal_hold_state' => 'active', 'legal_hold_version' => 5]), 'held queue fixture job update failed');
        $repo->deletionCreate($heldUid, 1, false);
    }
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'held-queue-eligible'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker->runOnce(true, false);
    dzn_assert_true(($stats['deletions_parked'] ?? 0) === 10, 'ten older held rows must be parked outside the claimable set');
    dzn_assert_true(($stats['deletions'] ?? 0) === 1, 'eligible deletion behind held rows must complete');
    $eligible = $repo->deletion($uid, 1);
    dzn_assert_true(($eligible['state'] ?? '') === 'completed', 'eligible deletion must finish despite older held rows');
    $heldRows = $db->fetchAll('SELECT state,attempts FROM deletion_jobs WHERE recording_uid<>? ORDER BY id', [$uid]);
    dzn_assert_true(count($heldRows) === 10, 'all ten held rows must remain');
    foreach ($heldRows as $heldRow) dzn_assert_true(($heldRow['state'] ?? '') === 'held' && (int) ($heldRow['attempts'] ?? -1) === 0, 'held deletion rows must be parked with zero attempts');
    echo "Held deletion queue progress: PASS\n";
} finally { dzn_cleanup($root); }

// 14a. Archived withdrawal before source deletion honours delete_archive, hold/release and replay.
$root = dzn_tmp('withdraw-archive-before');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'withdraw-before-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $job = $repo->job($uid);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    dzn_assert_true(($job['state'] ?? '') === 'archived' && $asset !== null && $confirmation !== null, 'archive-only fixture must exist');
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    dzn_assert_true(is_file($source) && is_file($archiveFile), 'source and archive must exist before withdrawal');
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'active', 'legal_hold_version' => 5]), 'hold fixture must apply');
    dzn_command($client, 'withdrawal_disposition', ['recording_uid' => $uid, 'content_version' => 1, 'reason' => 'withdrawal', 'delete_archive' => true], hash('sha256', 'withdraw-before-disposition'), null);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(true, false);
    $deletion = $repo->deletion($uid, 1);
    dzn_assert_true(is_file($source) && is_file($archiveFile), 'held archived withdrawal must retain source and archive');
    dzn_assert_true(($deletion['state'] ?? '') === 'held' && (int) ($deletion['delete_archive'] ?? 0) === 1, 'held archived withdrawal must park delete_archive work');
    dzn_assert_true(($repo->job($uid)['state'] ?? '') === 'deletion_required', 'withdrawal must mark the recorder job deletion_required');
    dzn_command($client, 'source_deletion', ['recording_uid' => $uid, 'content_version' => 1, 'legal_hold_state' => 'none', 'recording_version' => 6], hash('sha256', 'withdraw-before-release'), null);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(true, false);
    $deletion = $repo->deletion($uid, 1);
    $job = $repo->job($uid);
    dzn_assert_true(!is_file($source) && !is_file($archiveFile), 'released archived withdrawal must delete source and archive');
    dzn_assert_true(($deletion['state'] ?? '') === 'completed' && (int) ($deletion['delete_archive'] ?? 0) === 1 && ($job['state'] ?? '') === 'archived_vps_deleted', 'archived withdrawal must complete with archive deletion scope');
    $sourceDeleted = (array) $db->fetch("SELECT * FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=? AND content_version=1", [$uid]);
    $sourceDeletedPayload = json_decode((string) ($sourceDeleted['payload_json'] ?? ''), true);
    dzn_assert_true(is_array($sourceDeletedPayload) && ($sourceDeletedPayload['archive_deleted'] ?? false) === true, 'archive deletion receipt must report archive_deleted=true');
    $worker4 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker4->runOnce(true, false);
    $countBefore = (int) $db->scalar("SELECT COUNT(*) FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]);
    dzn_assert_true($countBefore === 1 && !is_file($archiveFile), 'withdrawal command replay must remain idempotent');
    echo "Archived withdrawal before source deletion (hold/release/replay): PASS\n";
} finally { dzn_cleanup($root); }

// 14b. Archived withdrawal after source deletion deletes the archive and records a distinct receipt.
$root = dzn_tmp('withdraw-archive-after');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'withdraw-after-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $worker->runOnce(false, false);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    $deletion = $repo->deletion($uid, 1);
    dzn_assert_true(!is_file($source) && is_file($archiveFile) && ($deletion['state'] ?? '') === 'completed' && (int) ($deletion['delete_archive'] ?? 0) === 0, 'source-only deletion fixture must complete first');
    dzn_command($client, 'withdrawal_disposition', ['recording_uid' => $uid, 'content_version' => 1, 'reason' => 'withdrawal_archive', 'delete_archive' => true], hash('sha256', 'withdraw-after-disposition'), null);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(true, false);
    $deletion = $repo->deletion($uid, 1);
    dzn_assert_true(!is_file($archiveFile) && ($deletion['state'] ?? '') === 'completed' && (int) ($deletion['delete_archive'] ?? 0) === 1, 'archived withdrawal after source deletion must delete the archive');
    dzn_assert_true(($repo->job($uid)['state'] ?? '') === 'archived_vps_deleted', 'archive deletion must return the recorder job to archived_vps_deleted');
    $rows = $db->fetchAll("SELECT * FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=? AND content_version=1 ORDER BY id", [$uid]);
    dzn_assert_true(count($rows) === 2, 'source-only and archive deletion receipts must be distinct outbox rows');
    $firstPayload = json_decode((string) $rows[0]['payload_json'], true);
    $secondPayload = json_decode((string) $rows[1]['payload_json'], true);
    dzn_assert_true(($firstPayload['archive_deleted'] ?? true) === false && ($secondPayload['archive_deleted'] ?? false) === true && (string) $rows[0]['payload_digest'] !== (string) $rows[1]['payload_digest'], 'archive deletion receipt must carry a distinct payload and identity');
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(true, false);
    $countAfter = (int) $db->scalar("SELECT COUNT(*) FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]);
    dzn_assert_true($countAfter === 2 && !is_file($archiveFile), 'archive withdrawal replay must not duplicate receipts');
    echo "Archived withdrawal after source deletion: PASS\n";
} finally { dzn_cleanup($root); }

// 15. Release must not revoke a live deletion lease and a stale owner cannot overwrite newer work.
$root = dzn_tmp('lease-race');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    $job = $repo->jobCreate(dzn_start_payload($uid));
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['state' => 'archived', 'legal_hold_state' => 'active', 'legal_hold_version' => 5]), 'lease race fixture job update failed');
    $repo->deletionCreate($uid, 1, false);
    $claimed = $repo->deletionClaim(1);
    dzn_assert_true(count($claimed) === 1, 'first worker must lease deletion work');
    $oldToken = (string) $claimed[0]['_lease_token'];
    $oldVersion = (int) $claimed[0]['version'];
    $before = $repo->deletion($uid, 1);
    $repo->deletionCreate($uid, 1, false, true);
    $after = $repo->deletion($uid, 1);
    dzn_assert_true(($before['state'] ?? '') === 'leased' && ($after['state'] ?? '') === 'leased' && (string) ($after['lease_token_digest'] ?? '') === (string) ($before['lease_token_digest'] ?? '') && (int) ($after['version'] ?? -1) === (int) ($before['version'] ?? -2), 'hold release must not revoke or rewrite a live deletion lease');
    $db->execute("UPDATE deletion_jobs SET lease_expires_at='2000-01-01 00:00:00' WHERE recording_uid=?", [$uid]);
    $recovered = $repo->recoverExpiredLeases();
    dzn_assert_true((int) ($recovered['deletion_jobs'] ?? 0) === 1, 'expired deletion lease must be recovered');
    $newlyClaimed = $repo->deletionClaim(1);
    dzn_assert_true(count($newlyClaimed) === 1, 'replacement worker must claim the deletion lease');
    dzn_assert_true(!$repo->deletionLeaseUpdate((int) $claimed[0]['id'], $oldVersion, Support::digest($oldToken), ['state' => 'completed', 'deletion_receipt' => 'stale']), 'stale lease owner must not complete newer work');
    $current = $repo->deletion($uid, 1);
    dzn_assert_true(($current['state'] ?? '') === 'leased' && !isset($current['deletion_receipt']) && (string) ($current['lease_token_digest'] ?? '') !== '' && (int) ($current['version'] ?? -1) === (int) ($newlyClaimed[0]['version'] ?? -2), 'stale completion must leave the replacement lease untouched');
    dzn_assert_true($repo->deletionLeaseUpdate((int) $newlyClaimed[0]['id'], (int) $newlyClaimed[0]['version'], Support::digest((string) $newlyClaimed[0]['_lease_token']), ['state' => 'completed', 'deletion_receipt' => 'fresh']), 'replacement lease owner must complete');
    $done = $repo->deletion($uid, 1);
    dzn_assert_true(($done['state'] ?? '') === 'completed' && ($done['deletion_receipt'] ?? '') === 'fresh', 'replacement completion must persist');
    echo "Deletion lease race fencing: PASS\n";
} finally { dzn_cleanup($root); }

// 16. Destructive deletion is fenced by the live lease and hold generation during authorization.
$root = dzn_tmp('destructive-fence');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'destructive-fence-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    dzn_assert_true(is_file($source) && is_file($archiveFile), 'destructive fence fixture must have source and archive');

    // Hold applied while the worker is authorizing blocks the destructive transaction.
    $client->beforeDeletionAuthorisation = function (string $recordingUid) use ($repo): void {
        $job = $repo->job($recordingUid);
        $repo->jobUpdate($recordingUid, (int) $job['version'], ['legal_hold_state' => 'active', 'legal_hold_version' => 5]);
    };
    $holdWorker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $holdStats = $holdWorker->runOnce(false, false);
    dzn_assert_true(is_file($source) && is_file($archiveFile), 'hold applied in flight must prevent both source and archive deletion');
    dzn_assert_true(($repo->deletion($uid, 1)['state'] ?? '') === 'held' && (int) ($holdStats['deletions_paused'] ?? 0) === 1, 'in-flight hold must park the deletion without a failure');

    // Release the hold durably, then let a replacement worker own the deletion before the old worker unlinks.
    $job = $repo->job($uid);
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'none', 'legal_hold_version' => 6]), 'release fixture must apply');
    dzn_assert_true(($repo->deletionCreate($uid, 1, false, true)['state'] ?? '') === 'pending', 'release must reopen held deletion work');
    $replacement = [];
    $client->beforeDeletionAuthorisation = function () use ($db, $repo, $uid, &$replacement): void {
        $db->execute("UPDATE deletion_jobs SET lease_expires_at='2000-01-01 00:00:00' WHERE recording_uid=?", [$uid]);
        $repo->recoverExpiredLeases();
        $replacement = $repo->deletionClaim(1);
    };
    $staleWorker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $staleStats = $staleWorker->runOnce(false, false);
    dzn_assert_true(count($replacement) === 1, 'replacement worker must claim the expired deletion lease');
    dzn_assert_true(is_file($source) && is_file($archiveFile), 'stale worker must not delete after a replacement lease exists');
    dzn_assert_true((int) ($staleStats['deletion_lease_lost'] ?? 0) === 1, 'stale worker must record the lost lease before any unlink');
    dzn_assert_true((string) ($repo->deletion($uid, 1)['state'] ?? '') === 'leased', 'replacement lease must remain untouched');
    $client->beforeDeletionAuthorisation = null;
    dzn_unlock('deletion_jobs', $db, $uid);
    $finishWorker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $finishWorker->runOnce(false, false);
    dzn_assert_true(!is_file($source) && is_file($archiveFile) && ($repo->deletion($uid, 1)['state'] ?? '') === 'completed', 'replacement worker must complete source cleanup without touching the archive');
    echo "Destructive lease and hold fencing: PASS\n";
} finally { dzn_cleanup($root); }

// 17. Withdrawal archive intent survives a live source-only lease and an in-flight scope upgrade.
$root = dzn_tmp('withdraw-live-lease');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'withdraw-live-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    $claimed = $repo->deletionClaim(1);
    dzn_assert_true(count($claimed) === 1 && ($repo->deletion($uid, 1)['state'] ?? '') === 'leased', 'source-only deletion must be leased');
    $before = $repo->deletion($uid, 1);
    $resumeFirst = $repo->deletionCreate($uid, 1, false, true);
    dzn_assert_true((int) ($resumeFirst['resume_requested'] ?? 0) === 1 && (int) ($resumeFirst['delete_archive'] ?? 1) === 0, 'release intent must persist on a live source-only lease');
    $upgraded = $repo->deletionCreate($uid, 1, true, false);
    dzn_assert_true(($upgraded['state'] ?? '') === 'leased' && (int) ($upgraded['delete_archive'] ?? 0) === 1 && (int) ($upgraded['resume_requested'] ?? 0) === 1, 'archive scope upgrade must persist monotonically on a live lease without losing release intent');
    dzn_assert_true((string) ($upgraded['lease_token_digest'] ?? '') === (string) ($before['lease_token_digest'] ?? '') && (int) ($upgraded['version'] ?? -1) === (int) ($before['version'] ?? -2), 'scope upgrade must not revoke or rewrite live lease ownership');
    $db->execute("UPDATE deletion_jobs SET lease_expires_at='2000-01-01 00:00:00' WHERE recording_uid=?", [$uid]);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    dzn_assert_true(($stats['deletions'] ?? 0) === 1 && !is_file($source) && !is_file($archiveFile), 'recovered live lease must delete both source and archive');
    $row = $db->fetch("SELECT payload_json FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=? ORDER BY id DESC LIMIT 1", [$uid]);
    $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
    dzn_assert_true(($payload['archive_deleted'] ?? false) === true && ($repo->deletion($uid, 1)['state'] ?? '') === 'completed', 'archive deletion receipt must prove archive scope completion');
    echo "Withdrawal scope on live lease: PASS\n";
} finally { dzn_cleanup($root); }

$root = dzn_tmp('withdraw-inflight-upgrade');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'withdraw-inflight-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    $client->beforeDeletionAuthorisation = function () use ($repo, $uid): void { $repo->deletionCreate($uid, 1, true); };
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    dzn_assert_true(is_file($source) && is_file($archiveFile), 'scope upgrade during authorization must not delete under the stale source-only scope');
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && (int) ($row['delete_archive'] ?? 0) === 1 && (int) ($stats['deletions_requeued'] ?? 0) === 1, 'worker must requeue the upgraded archive scope');
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    dzn_assert_true(!is_file($source) && !is_file($archiveFile) && ($repo->deletion($uid, 1)['state'] ?? '') === 'completed', 'next run must complete upgraded archive deletion');
    echo "In-flight withdrawal scope upgrade: PASS\n";
} finally { dzn_cleanup($root); }

// 18. Release intent arriving while a WordPress hold refusal is in flight must not park the row forever.
$root = dzn_tmp('hold-release-race');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'hold-release-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $client->deletionAuthorised = false;
    $client->deletionReason = 'legal_hold_active';
    $client->beforeDeletionAuthorisation = function () use ($repo, $uid): void {
        $job = $repo->job($uid);
        $repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'active', 'legal_hold_version' => 5]);
        $job = $repo->job($uid);
        $repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'none', 'legal_hold_version' => 6]);
        $repo->deletionCreate($uid, 1, false, true);
    };
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(is_file($source), 'in-flight WordPress refusal must not delete after the release intent arrived');
    dzn_assert_true(($row['state'] ?? '') === 'pending' && (int) ($row['attempts'] ?? -1) === 0 && (int) ($row['resume_requested'] ?? 1) === 0, 'release intent must survive refusal and reopen the leased deletion');
    dzn_assert_true((int) ($stats['deletions_requeued'] ?? 0) === 1 && (int) ($stats['deletion_failures'] ?? 0) === 0, 'release race must requeue without spending an attempt');
    $client->deletionAuthorised = true;
    $client->deletionReason = 'authorised';
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    dzn_assert_true(!is_file($source) && ($repo->deletion($uid, 1)['state'] ?? '') === 'completed', 'next worker must complete after the release race');
    echo "Legal-hold release race: PASS\n";
} finally { dzn_cleanup($root); }

// 19. Crash after source unlink but before progress persistence recovers from the durable operation record.
$root = dzn_tmp('source-crash');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'source-crash-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $db->pdo()->exec("CREATE TRIGGER source_progress_failure BEFORE UPDATE ON deletion_jobs FOR EACH ROW WHEN NEW.operation_phase = 'source_deleted' BEGIN SELECT RAISE(ABORT, 'injected source progress failure'); END");
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    $db->pdo()->exec('DROP TRIGGER source_progress_failure');
    dzn_assert_true(!is_file($source) && (int) ($stats['deletion_failures'] ?? 0) === 1, 'injected failure after unlink must retain durable prepared state');
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && ($row['operation_phase'] ?? '') === 'source_prepared', 'failed source progress must leave the prepared operation recoverable');
    $originalPermit = (string) ($row['operation_authorisation_id'] ?? '');
    dzn_assert_true(preg_match('/^[a-f0-9]{32}$/D', $originalPermit) === 1, 'prepared source operation must retain its original permit');
    $job = $repo->job($uid);
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'active', 'legal_hold_version' => 9]), 'hold after unlink fixture must apply');
    $authCallsBefore = $client->deletionAuthorisationCalls;
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $recovered = $worker3->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true((int) ($recovered['deletions'] ?? 0) === 1 && ($row['state'] ?? '') === 'completed', 'retry must reconcile and complete the source deletion during a later hold');
    dzn_assert_true(str_contains((string) ($row['deletion_receipt'] ?? ''), 'dev=') && str_contains((string) ($row['deletion_receipt'] ?? ''), 'archive_deleted=0'), 'recovered source receipt must retain prepared identity evidence');
    $outbox = (array) $db->fetch("SELECT * FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]);
    $payload = json_decode((string) ($outbox['payload_json'] ?? ''), true);
    dzn_assert_true(($payload['archive_deleted'] ?? true) === false && ($payload['authorisation_id'] ?? '') === $originalPermit && (int) $client->deletionAuthorisationCalls === $authCallsBefore, 'source recovery must emit one receipt under the original permit without requesting a new deletion');
    dzn_assert_true(($repo->job($uid)['state'] ?? '') === 'archived_vps_deleted' && ($repo->job($uid)['legal_hold_state'] ?? '') === 'active', 'source recovery must finish job bookkeeping while preserving the later hold');
    echo "Source unlink crash recovery: PASS\n";
} finally { dzn_cleanup($root); }

// 20. Crash after archive deletion but before outbox persistence recovers using the archive_prepared operation record.
$root = dzn_tmp('archive-crash');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'archive-crash-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $repo->deletionCreate($uid, 1, true);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    $db->pdo()->exec("CREATE TRIGGER archive_outbox_failure BEFORE INSERT ON service_outbox FOR EACH ROW WHEN NEW.event_type = 'source_deleted' BEGIN SELECT RAISE(ABORT, 'injected_archive_outbox_failure'); END");
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    dzn_assert_true(!is_file($source) && !is_file($archiveFile) && (int) ($stats['deletion_failures'] ?? 0) === 1, 'failure after archive delete must not lose deletion evidence');
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && ($row['operation_phase'] ?? '') === 'archive_prepared', 'archive deletion must remain recoverable at archive_prepared');
    $originalPermit = (string) ($row['operation_authorisation_id'] ?? '');
    dzn_assert_true(preg_match('/^[a-f0-9]{32}$/D', $originalPermit) === 1, 'archive deletion must retain its original permit');
    dzn_assert_true((int) $db->scalar("SELECT COUNT(*) FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]) === 0, 'failed final transaction must not leave a partial receipt');
    $job = $repo->job($uid);
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'active', 'legal_hold_version' => 11]), 'hold after archive unlink fixture must apply');
    $authCallsBefore = $client->deletionAuthorisationCalls;
    unlink($config->get('archive_mount_marker'));
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $workerProbe = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $workerProbe->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && str_contains((string) ($row['last_error'] ?? ''), 'archive_mount_absent'), 'transient archive probe failure during hold must remain retryable with the real error');
    dzn_assert_true((int) $db->scalar("SELECT COUNT(*) FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]) === 0, 'probe failure during hold must not emit a receipt');
    file_put_contents($config->get('archive_mount_marker'), 'mbox-test-node');
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $workerReceiptFailure = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $workerReceiptFailure->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && (string) ($row['last_error'] ?? '') !== '' && (string) ($row['last_error'] ?? '') !== 'recording_legal_hold_active', 'transient receipt-write failure during hold must remain retryable with the real error');
    dzn_assert_true((int) $client->deletionAuthorisationCalls === $authCallsBefore, 'receipt recovery retries must not request new deletion authorization');
    $db->pdo()->exec('DROP TRIGGER archive_outbox_failure');
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $recovered = $worker3->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    $outbox = (array) $db->fetch("SELECT * FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]);
    $payload = json_decode((string) ($outbox['payload_json'] ?? ''), true);
    dzn_assert_true((int) ($recovered['deletions'] ?? 0) === 1 && ($row['state'] ?? '') === 'completed', 'retry must finalize the already-deleted archive during a later hold');
    dzn_assert_true(($payload['archive_deleted'] ?? false) === true && ($payload['authorisation_id'] ?? '') === $originalPermit && (int) $client->deletionAuthorisationCalls === $authCallsBefore && str_contains((string) ($row['deletion_receipt'] ?? ''), 'archive_deleted=1'), 'archive recovery must emit the archive receipt under the original permit without a new deletion request');
    dzn_assert_true(($repo->job($uid)['state'] ?? '') === 'archived_vps_deleted' && ($repo->job($uid)['legal_hold_state'] ?? '') === 'active' && ($repo->asset($uid, 1)['state'] ?? '') === 'deleted', 'archive recovery must complete job and asset bookkeeping while preserving the later hold');
    echo "Archive delete crash recovery: PASS\n";
} finally { dzn_cleanup($root); }

// 21. PostgreSQL migration bootstrap and additive columns are serialized inside the advisory-lock transaction.
$root = dzn_tmp('pg-migration');
try {
    $probe = new PostgresMigrationProbePdo();
    $db = new Database(dzn_config($root, ['database_dsn' => 'pgsql:host=127.0.0.1;dbname=unused']), $probe);
    $db->migrate();
    $log = $probe->log;
    dzn_assert_true(count($log) > 10 && $log[0] === ['exec', 'BEGIN'] && $log[1] === ['query', "SELECT pg_advisory_xact_lock(hashtext('dzn_recorder_schema'))"], 'PostgreSQL migration must begin and take the advisory lock before any DDL');
    dzn_assert_true($log[count($log) - 1] === ['exec', 'COMMIT'], 'PostgreSQL migration must commit after schema bootstrap and additive columns');
    $sawSchema = false; $sawRecordingAlter = false; $sawDeletionAlters = 0;
    for ($i = 2; $i < count($log) - 1; $i++) {
        $sql = (string) $log[$i][1];
        dzn_assert_true(str_starts_with($sql, 'CREATE ') || str_starts_with($sql, 'ALTER TABLE '), 'PostgreSQL migration must run only schema DDL inside the locked transaction');
        if (str_starts_with($sql, 'CREATE TABLE') || str_starts_with($sql, 'CREATE INDEX')) $sawSchema = true;
        if (str_starts_with($sql, 'ALTER TABLE recording_jobs ADD COLUMN IF NOT EXISTS legal_hold_version')) $sawRecordingAlter = true;
        if (str_starts_with($sql, 'ALTER TABLE deletion_jobs ADD COLUMN IF NOT EXISTS')) $sawDeletionAlters++;
    }
    dzn_assert_true($sawSchema && $sawRecordingAlter && $sawDeletionAlters === 7, 'PostgreSQL migration must bootstrap tables and add all additive columns under the same lock');
    $clockProbe = new PostgresMigrationProbePdo();
    $clockDb = new Database(dzn_config($root, ['database_dsn' => 'pgsql:host=127.0.0.1;dbname=unused']), $clockProbe);
    $clockDb->now();
    $clockSql = (string) ($clockProbe->log[0][1] ?? '');
    dzn_assert_true(str_contains($clockSql, 'clock_timestamp()') && !str_contains($clockSql, 'now()'), 'PostgreSQL database clock must use clock_timestamp() so lease checks stay fresh inside transactions');
    echo "PostgreSQL migration serialization ordering: PASS\n";
} finally { dzn_cleanup($root); }

// 22. A WordPress-only hold committed between authorize and confirm blocks destructive work; expired authorization is enforced.
$root = dzn_tmp('wp-hold-gap');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'wp-hold-gap-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    $client->holdAfterDeletionAuthorize = true;
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    dzn_assert_true(is_file($source) && is_file($archiveFile), 'WordPress-only hold between authorize and confirm must prevent deletion');
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'held' && ($row['operation_phase'] ?? '') === 'source_prepared' && (int) ($stats['deletions_paused'] ?? 0) === 1, 'hold refusal must park the prepared deletion without losing its operation record');
    $client->deletionAuthorised = true; $client->deletionReason = 'authorised';
    dzn_assert_true(($repo->deletionCreate($uid, 1, false, true)['state'] ?? '') === 'pending', 'release must reopen held deletion');
    $client->deletionAuthorisationExpiryOffset = -5;
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $expiredStats = $worker3->runOnce(false, false);
    dzn_assert_true(is_file($source) && is_file($archiveFile) && (int) ($expiredStats['deletions_requeued'] ?? 0) === 1 && (int) ($expiredStats['deletion_failures'] ?? 0) === 0, 'expired authorization must requeue without deleting source or archive');
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && ($row['operation_phase'] ?? '') === 'source_prepared' && (int) ($row['attempts'] ?? -1) === 0, 'expired authorization must leave recoverable prepared work');
    $client->deletionAuthorisationExpiryOffset = 120;
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker4 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker4->runOnce(false, false);
    dzn_assert_true(!is_file($source) && is_file($archiveFile) && ($repo->deletion($uid, 1)['state'] ?? '') === 'completed', 'fresh authorization must complete source cleanup');
    echo "WordPress-only hold gap and authorization expiry: PASS\n";
} finally { dzn_cleanup($root); }

// 23. Archive mount loss is distinguishable from verified absence; legacy missing-source deletion needs evidence.
$root = dzn_tmp('archive-identity-recovery');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'archive-identity-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    @unlink($source);
    $row = $repo->deletion($uid, 1);
    $db->execute("UPDATE deletion_jobs SET delete_archive=1,operation_phase='archive_prepared',archive_object_key=?,source_size=?,source_sha256=?,updated_at=?,version=version+1 WHERE id=?", [$confirmation['destination_object_key'], (int) $asset['bytes'], (string) $asset['sha256'], $db->now(), (int) $row['id']]);
    unlink($config->get('archive_mount_marker'));
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $lostStats = $worker2->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(is_file($archiveFile) && ($row['state'] ?? '') !== 'completed' && (int) ($lostStats['deletion_failures'] ?? 0) === 1, 'archive mount loss must not produce archive deletion completion');
    dzn_assert_true(str_contains((string) ($row['last_error'] ?? ''), 'archive_mount_absent'), 'archive mount loss must record the mount failure');
    dzn_assert_true((int) $db->scalar("SELECT COUNT(*) FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]) === 0, 'archive mount loss must not emit a deletion receipt');
    file_put_contents($config->get('archive_mount_marker'), 'mbox-test-node');
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    dzn_assert_true(!is_file($archiveFile) && ($repo->deletion($uid, 1)['state'] ?? '') === 'completed', 'verified mounts must recover the prepared archive deletion');
    $outbox = (array) $db->fetch("SELECT payload_json FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=? ORDER BY id DESC LIMIT 1", [$uid]);
    $payload = json_decode((string) ($outbox['payload_json'] ?? ''), true);
    dzn_assert_true(($payload['archive_deleted'] ?? false) === true, 'recovered archive deletion must emit the archive receipt');
    echo "Archive mount loss recovery: PASS\n";
} finally { dzn_cleanup($root); }

$root = dzn_tmp('legacy-missing-evidence');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'legacy-missing-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    @unlink($source);
    $repo->deletionCreate($uid, 1, true);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(is_file($archiveFile) && ($row['state'] ?? '') !== 'completed' && str_contains((string) ($row['last_error'] ?? ''), 'recording_source_missing'), 'withdrawal intent alone must not prove a missing source was deleted');
    $job = $repo->job($uid);
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['state' => 'archived_vps_deleted']), 'legacy source deletion fixture must apply');
    unlink($config->get('archive_mount_marker'));
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    dzn_assert_true(is_file($archiveFile) && ($repo->deletion($uid, 1)['state'] ?? '') !== 'completed', 'legacy archive recovery must not complete while the mount is absent');
    file_put_contents($config->get('archive_mount_marker'), 'mbox-test-node');
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker4 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker4->runOnce(false, false);
    dzn_assert_true(!is_file($archiveFile) && ($repo->deletion($uid, 1)['state'] ?? '') === 'completed' && ($repo->job($uid)['state'] ?? '') === 'archived_vps_deleted', 'legacy evidenced withdrawal must complete once the verified mount is available');
    echo "Legacy missing-source evidence and mount recovery: PASS\n";
} finally { dzn_cleanup($root); }

// 24. Newer release generation mismatch and generic failures honor persisted resume_intent on the final attempt.
$root = dzn_tmp('generation-mismatch');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'generation-mismatch-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $db->execute('UPDATE deletion_jobs SET attempts=7,max_attempts=8 WHERE recording_uid=?', [$uid]);
    $client->deletionAuthorised = false; $client->deletionReason = 'legal_hold_state_mismatch';
    $client->beforeDeletionAuthorisation = function () use ($repo, $uid): void {
        $job = $repo->job($uid);
        $repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'none', 'legal_hold_version' => 6]);
        $repo->deletionCreate($uid, 1, false, true);
    };
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(is_file($source) && ($row['state'] ?? '') === 'pending' && (int) ($row['attempts'] ?? -1) === 0, 'generation mismatch with persisted release must reopen pending instead of stranding failed');
    dzn_assert_true((int) ($stats['deletions_requeued'] ?? 0) === 1 && (int) ($stats['deletion_failures'] ?? 0) === 0, 'generation mismatch must enter the release-aware path');
    $client->deletionAuthorised = true; $client->deletionReason = 'authorised';
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    dzn_assert_true(!is_file($source) && ($repo->deletion($uid, 1)['state'] ?? '') === 'completed', 'released deletion must complete on the next fresh generation');
    echo "Release generation mismatch: PASS\n";
} finally { dzn_cleanup($root); }

$root = dzn_tmp('generic-failure-resume');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'generic-failure-resume-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $db->execute('UPDATE deletion_jobs SET attempts=7,max_attempts=8 WHERE recording_uid=?', [$uid]);
    $client->deletionAuthorised = false; $client->deletionReason = 'archive_digest_mismatch';
    $client->beforeDeletionAuthorisation = function () use ($repo, $uid): void {
        $job = $repo->job($uid);
        $repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'none', 'legal_hold_version' => 6]);
        $repo->deletionCreate($uid, 1, false, true);
    };
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(is_file($source) && ($row['state'] ?? '') === 'pending' && (int) ($row['attempts'] ?? -1) === 0, 'generic failure with persisted release must not mark the final attempt failed');
    echo "Generic failure with release intent: PASS\n";
} finally { dzn_cleanup($root); }

// 25. A persisted completion acknowledgement is reused after a crash instead of re-executing or rebuilding a conflicting payload.
$root = dzn_tmp('ack-recovery');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    $commandKey = hash('sha256', 'ack-recovery-start');
    dzn_command($client, 'start', dzn_start_payload($uid), $commandKey, 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->pullCommands();
    $worker->runOnce(false, true);
    $completionKey = Support::digest('dzn-recorder-event|' . 'command_completed|' . $commandKey);
    $ack = (array) $db->fetch('SELECT * FROM service_outbox WHERE idempotency_key=?', [$completionKey]);
    $legacyPayload = json_decode((string) $ack['payload_json'], true);
    unset($legacyPayload['completion_basis']);
    $legacyPayload['occurred_at'] = '2026-01-01 00:00:00';
    $legacyJson = Support::canonicalJson($legacyPayload);
    $legacyDigest = Support::payloadDigest($legacyPayload);
    $db->execute('UPDATE service_outbox SET payload_json=?,payload_digest=? WHERE id=?', [$legacyJson, $legacyDigest, (int) $ack['id']]);
    $inbox = (array) $db->fetch('SELECT * FROM service_inbox WHERE idempotency_key=?', [$commandKey]);
    $db->execute("UPDATE service_inbox SET state='pending',lease_token_digest=NULL,lease_expires_at=NULL,result_code=NULL,processed_at=NULL WHERE id=?", [(int) $inbox['id']]);
    $egress = new FakeEgress();
    $worker2 = new Worker($config, $repo, $storage, $egress, new LocalArchiveAdapter($config), new MediaVerifier(), new SystemClock(), $client);
    $stats = $worker2->runOnce(false, true);
    $afterInbox = (array) $db->fetch('SELECT state FROM service_inbox WHERE id=?', [(int) $inbox['id']]);
    $afterAck = (array) $db->fetch('SELECT payload_digest FROM service_outbox WHERE id=?', [(int) $ack['id']]);
    dzn_assert_true((int) ($stats['inbox_completed'] ?? 0) === 1 && (int) ($stats['inbox_failed'] ?? 0) === 0, 'existing acknowledgement must close the restored inbox lease without conflict');
    dzn_assert_true(($afterInbox['state'] ?? '') === 'completed' && $egress->startCalls === 0, 'existing acknowledgement must skip re-executing the handler');
    dzn_assert_true((string) ($afterAck['payload_digest'] ?? '') === $legacyDigest && (int) $db->scalar('SELECT COUNT(*) FROM service_outbox WHERE idempotency_key=?', [$completionKey]) === 1, 'existing acknowledgement payload must be reused unchanged');
    echo "Command acknowledgement crash recovery: PASS\n";
} finally { dzn_cleanup($root); }

// 26. Permit deadline is enforced at the actual source unlink and after archive probing.
$root = dzn_tmp('source-deadline');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'source-deadline-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $clock = new StepClock(time(), 4, 300);
    $worker2 = new Worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), new MediaVerifier(), $clock, $client);
    $stats = $worker2->runOnce(false, false);
    dzn_assert_true(is_file($source), 'permit expiry reached during hashing must prevent the source unlink');
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && ($row['operation_phase'] ?? '') === 'source_prepared' && (int) ($stats['deletions_requeued'] ?? 0) === 1, 'mid-preparation expiry must requeue the prepared cancellation');
    echo "Source unlink deadline enforcement: PASS\n";
} finally { dzn_cleanup($root); }

$root = dzn_tmp('archive-deadline');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'archive-deadline-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    @unlink($source);
    $row = $repo->deletion($uid, 1);
    $db->execute("UPDATE deletion_jobs SET delete_archive=1,operation_phase='archive_prepared',archive_object_key=?,source_size=?,source_sha256=?,updated_at=?,version=version+1 WHERE id=?", [$confirmation['destination_object_key'], (int) $asset['bytes'], (string) $asset['sha256'], $db->now(), (int) $row['id']]);
    $clock = new StepClock(time(), 4, 300);
    $worker2 = new Worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), new MediaVerifier(), $clock, $client);
    $stats = $worker2->runOnce(false, false);
    dzn_assert_true(is_file($archiveFile), 'permit expiry after archive probing must prevent archive unlink');
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && ($row['operation_phase'] ?? '') === 'archive_prepared' && (int) ($stats['deletions_requeued'] ?? 0) === 1, 'archive probe expiry must requeue the prepared archive deletion');
    $local = new LocalArchiveAdapter($config);
    $expired = false;
    $expectedKey = (string) $confirmation['destination_object_key'];
    $expectedSha = (string) $confirmation['destination_sha256'];
    $expectedBytes = (int) $asset['bytes'];
    $expectedReceipt = (string) $confirmation['durable_commit_receipt'];
    try { $local->delete($expectedKey, time() - 5, $expectedSha, $expectedBytes, $expectedReceipt); } catch (Throwable $error) { $expired = str_contains($error->getMessage(), 'archive_deletion_deadline_expired'); }
    dzn_assert_true($expired && is_file($archiveFile), 'local archive adapter must enforce the deletion deadline at unlink');
    $receiptClock = new StepClock(time(), 2, 300);
    $expiredDuringReceipt = false;
    try { (new LocalArchiveAdapter($config, null, $receiptClock))->delete($expectedKey, time() + 10, $expectedSha, $expectedBytes, $expectedReceipt); } catch (Throwable $error) { $expiredDuringReceipt = str_contains($error->getMessage(), 'archive_deletion_deadline_expired'); }
    dzn_assert_true($expiredDuringReceipt && is_file($archiveFile), 'deadline expiry during receipt collection must prevent unlink');
    $backupContent = (string) file_get_contents($archiveFile);
    file_put_contents($archiveFile, 'replaced-before-unlink', LOCK_EX);
    $replaced = false;
    try { $local->delete($expectedKey, time() + 60, $expectedSha, $expectedBytes, $expectedReceipt); } catch (Throwable $error) { $replaced = str_contains($error->getMessage(), 'archive_object_identity_mismatch'); }
    dzn_assert_true($replaced && is_file($archiveFile), 'archive replacement between verification and unlink must be refused');
    file_put_contents($archiveFile, $backupContent, LOCK_EX);
    echo "Archive deadline enforcement: PASS\n";
} finally { dzn_cleanup($root); }

// 27. Inaccessible or missing archive parents are errors, not verified absence.
$root = dzn_tmp('probe-strict');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $archive = new LocalArchiveAdapter($config);
    $missingParent = false;
    try { $archive->exists('01ARZ3NDEKTSV4RRFFQ69G5FAV/1/' . hash('sha256', 'missing-parent') . '.mp4'); } catch (Throwable $error) { $missingParent = str_contains($error->getMessage(), 'archive_parent_missing'); }
    dzn_assert_true($missingParent, 'probe with missing parent directory must fail closed');
    $parent = $config->get('archive_root') . '/01ARZ3NDEKTSV4RRFFQ69G5FAV/1';
    mkdir($parent, 0700, true);
    dzn_assert_true($archive->exists('01ARZ3NDEKTSV4RRFFQ69G5FAV/1/' . hash('sha256', 'missing-file') . '.mp4') === false, 'probe with existing parent and absent file must be verified absence');
    echo "Strict archive probe classification: PASS\n";
} finally { dzn_cleanup($root); }

// 28. Withdrawal after source-only cleanup keeps an operation record and recovers archive deletion after outbox failure.
$root = dzn_tmp('source-cleaned-upgrade-crash');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'source-cleaned-upgrade-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $worker->runOnce(false, false);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    dzn_assert_true(!is_file($source) && is_file($archiveFile), 'source-only cleanup fixture must leave the archive');
    $upgraded = $repo->deletionCreate($uid, 1, true);
    dzn_assert_true(($upgraded['state'] ?? '') === 'pending' && ($upgraded['operation_phase'] ?? '') === 'source_deleted', 'source-only completion upgrade must retain the source-deleted operation phase');
    $db->pdo()->exec("CREATE TRIGGER upgrade_archive_outbox_failure BEFORE INSERT ON service_outbox FOR EACH ROW WHEN NEW.event_type = 'source_deleted' BEGIN SELECT RAISE(ABORT, 'injected upgrade outbox failure'); END");
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    $db->pdo()->exec('DROP TRIGGER upgrade_archive_outbox_failure');
    dzn_assert_true(!is_file($archiveFile) && (int) ($stats['deletion_failures'] ?? 0) === 1, 'outbox failure after archive unlink must be recoverable from prepared phase');
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && ($row['operation_phase'] ?? '') === 'archive_prepared', 'failed archive finalization must retain archive_prepared evidence');
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    $outbox = (array) $db->fetch("SELECT payload_json FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=? AND payload_json LIKE '%\"archive_deleted\":true%' ORDER BY id DESC LIMIT 1", [$uid]);
    $payload = json_decode((string) ($outbox['payload_json'] ?? ''), true);
    dzn_assert_true(($row['state'] ?? '') === 'completed' && ($payload['archive_deleted'] ?? false) === true && ($repo->job($uid)['state'] ?? '') === 'archived_vps_deleted', 'retry must finalize the already-deleted archive and emit its receipt');
    echo "Source-cleanup upgrade crash recovery: PASS\n";
} finally { dzn_cleanup($root); }

// 29. Reconcile-based release resumes held deletion work before WordPress receives the archive receipt.
$root = dzn_tmp('release-before-receipt');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'release-before-receipt-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $job = $repo->job($uid);
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'active', 'legal_hold_version' => 5]), 'hold fixture must apply');
    $repo->parkHeldDeletions();
    dzn_assert_true(($repo->deletion($uid, 1)['state'] ?? '') === 'held', 'hold fixture must park the deletion row');
    dzn_command($client, 'reconcile', ['recording_uid' => $uid, 'content_version' => 1, 'legal_hold_state' => 'none', 'recording_version' => 6], hash('sha256', 'release-before-receipt-release'), null);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(true, true);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'pending' && (int) ($row['attempts'] ?? -1) === 0 && ($repo->job($uid)['legal_hold_state'] ?? '') === 'none', 'reconcile release must reopen an existing held deletion row');
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    dzn_assert_true(($repo->deletion($uid, 1)['state'] ?? '') === 'completed', 'resumed row must complete deletion');
    echo "Release before archive receipt: PASS\n";
} finally { dzn_cleanup($root); }

$root = dzn_tmp('release-no-deletion-row');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'release-no-row-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $job = $repo->job($uid);
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'active', 'legal_hold_version' => 5]), 'hold fixture must apply');
    $db->execute('DELETE FROM deletion_jobs WHERE recording_uid=?', [$uid]);
    dzn_command($client, 'reconcile', ['recording_uid' => $uid, 'content_version' => 1, 'legal_hold_state' => 'none', 'recording_version' => 6], hash('sha256', 'release-no-row-release'), null);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(true, true);
    dzn_assert_true($repo->deletion($uid, 1) === null, 'reconcile release must not create deletion work without an existing row');
    echo "Reconcile without deletion work: PASS\n";
} finally { dzn_cleanup($root); }

// 30. Legacy evidenced archive deletion uses the durable prepared path and original permit across a hold.
$root = dzn_tmp('legacy-archive-crash');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'legacy-archive-crash-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $confirmation = $repo->confirmationFor($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    $archiveFile = $config->get('archive_root') . '/' . $confirmation['destination_object_key'];
    @unlink($source);
    $job = $repo->job($uid);
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['state' => 'archived_vps_deleted']), 'legacy evidence fixture must apply');
    $repo->deletionCreate($uid, 1, true);
    $db->pdo()->exec("CREATE TRIGGER legacy_archive_outbox_failure BEFORE INSERT ON service_outbox FOR EACH ROW WHEN NEW.event_type = 'source_deleted' BEGIN SELECT RAISE(ABORT, 'injected legacy archive outbox failure'); END");
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $stats = $worker2->runOnce(false, false);
    $db->pdo()->exec('DROP TRIGGER legacy_archive_outbox_failure');
    dzn_assert_true(!is_file($archiveFile) && (int) ($stats['deletion_failures'] ?? 0) === 1, 'legacy archive unlink must enter the prepared crash-recoverable path');
    $row = $repo->deletion($uid, 1);
    $originalPermit = (string) ($row['operation_authorisation_id'] ?? '');
    dzn_assert_true(($row['state'] ?? '') === 'pending' && ($row['operation_phase'] ?? '') === 'archive_prepared' && (int) ($row['operation_source_missing'] ?? 0) === 1 && preg_match('/^[a-f0-9]{32}$/D', $originalPermit) === 1, 'legacy archive recovery must preserve archive_prepared, source-missing flag and original permit');
    dzn_assert_true((int) $db->scalar("SELECT COUNT(*) FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]) === 0, 'failed legacy archive finalization must not leave a partial receipt');
    $job = $repo->job($uid);
    dzn_assert_true($repo->jobUpdate($uid, (int) $job['version'], ['legal_hold_state' => 'active', 'legal_hold_version' => 13]), 'hold after legacy archive unlink fixture must apply');
    $authCallsBefore = $client->deletionAuthorisationCalls;
    $db->execute('UPDATE deletion_jobs SET available_at=? WHERE recording_uid=?', [$db->now(), $uid]);
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $recovered = $worker3->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    $rows = $db->fetchAll("SELECT payload_json FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=? ORDER BY id", [$uid]);
    $payload = json_decode((string) ($rows[0]['payload_json'] ?? ''), true);
    dzn_assert_true(count($rows) === 1 && (int) ($recovered['deletions'] ?? 0) === 1 && ($row['state'] ?? '') === 'completed', 'legacy archive recovery must emit exactly one receipt and complete');
    dzn_assert_true(($payload['archive_deleted'] ?? false) === true && ($payload['authorisation_id'] ?? '') === $originalPermit && (int) $client->deletionAuthorisationCalls === $authCallsBefore && str_contains((string) ($payload['deletion_receipt'] ?? ''), 'source_missing=1'), 'legacy archive recovery must reuse the original permit and source-missing evidence without new deletion authorization');
    echo "Legacy archive crash recovery: PASS\n";
} finally { dzn_cleanup($root); }

// 31. Pi helper fresh-tree operations and destructive boundary identity/deadline checks.
$root = dzn_tmp('pi-helper-fresh');
try {
    $archiveRoot = $root . '/archive';
    mkdir($archiveRoot, 0700, true);
    $marker = $root . '/marker';
    file_put_contents($marker, 'mbox-test-node');
    $helper = dirname(__DIR__, 3) . '/services/infra/pi-archive-shell.py';
    $runPi = static function (array $payload) use ($archiveRoot, $marker, $helper): array {
        $encoded = rtrim(strtr(base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $env = ['SSH_ORIGINAL_COMMAND' => 'dzn-archive-op ' . $encoded, 'DZN_ARCHIVE_ROOT' => $archiveRoot, 'DZN_ARCHIVE_MARKER' => $marker, 'PATH' => (string) getenv('PATH')];
        $process = proc_open(['python3', $helper], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($process)) throw new RuntimeException('pi helper process failed');
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($process);
        $decoded = json_decode(trim($stdout), true);
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'json' => is_array($decoded) ? $decoded : null];
    };
    $lesson = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    $uid = Support::uid();
    $content = 'fresh-pi-archive-content';
    $sha = hash('sha256', $content);
    $bytes = strlen($content);
    $tempKey = $lesson . '/' . $uid . '/1/' . $sha . '.mp4.part';
    $finalKey = $lesson . '/' . $uid . '/1/' . $sha . '.mp4';
    $missingParent = $runPi(['op' => 'probe', 'path' => $finalKey]);
    dzn_assert_true($missingParent['code'] !== 0 && str_contains($missingParent['stderr'], 'archive_parent_missing'), 'absent parent must be an error for strict absence');
    $mkdir = $runPi(['op' => 'mkdir', 'path' => dirname($finalKey)]);
    dzn_assert_true($mkdir['code'] === 0, 'helper mkdir must create fresh transfer directories');
    $absent = $runPi(['op' => 'probe', 'path' => $finalKey]);
    dzn_assert_true($absent['code'] === 0 && ($absent['json']['exists'] ?? true) === false, 'verified parent absence must report exists=false');
    file_put_contents($archiveRoot . '/' . $tempKey, $content);
    $commit = $runPi(['op' => 'commit', 'temporary' => $tempKey, 'final' => $finalKey, 'sha256' => $sha, 'bytes' => $bytes]);
    dzn_assert_true($commit['code'] === 0 && ($commit['json']['ok'] ?? false) === true && !empty($commit['json']['receipt']), 'fresh directory commit must succeed');
    $receipt = (string) $commit['json']['receipt'];
    $probe = $runPi(['op' => 'probe', 'path' => $finalKey]);
    dzn_assert_true($probe['code'] === 0 && ($probe['json']['exists'] ?? false) === true && ($probe['json']['sha256'] ?? '') === $sha, 'probe must verify committed object');
    $legacyDelete = $runPi(['op' => 'delete', 'path' => $finalKey, 'deadline' => time() + 60, 'sha256' => $sha, 'bytes' => $bytes, 'receipt' => $receipt]);
    dzn_assert_true($legacyDelete['code'] !== 0 && str_contains($legacyDelete['stderr'], 'archive_operation_invalid') && is_file($archiveRoot . '/' . $finalKey), 'base-format delete operation must be refused by versioned helper before unlink');
    $wrongIdentity = $runPi(['op' => 'delete_v2', 'path' => $finalKey, 'deadline' => time() + 60, 'sha256' => hash('sha256', 'other'), 'bytes' => $bytes, 'receipt' => $receipt]);
    dzn_assert_true($wrongIdentity['code'] !== 0 && str_contains($wrongIdentity['stderr'], 'archive_object_identity_mismatch') && is_file($archiveRoot . '/' . $finalKey), 'Pi delete must reject confirmed identity mismatch before unlink');
    $expired = $runPi(['op' => 'delete_v2', 'path' => $finalKey, 'deadline' => time() - 5, 'sha256' => $sha, 'bytes' => $bytes, 'receipt' => $receipt]);
    dzn_assert_true($expired['code'] !== 0 && str_contains($expired['stderr'], 'archive_deletion_deadline_expired') && is_file($archiveRoot . '/' . $finalKey), 'Pi delete must enforce deadline before unlink');
    $deleted = $runPi(['op' => 'delete_v2', 'path' => $finalKey, 'deadline' => time() + 60, 'sha256' => $sha, 'bytes' => $bytes, 'receipt' => $receipt]);
    dzn_assert_true($deleted['code'] === 0 && ($deleted['json']['ok'] ?? false) === true && !is_file($archiveRoot . '/' . $finalKey), 'Pi delete with confirmed identity and fresh deadline must succeed');
    $afterDelete = $runPi(['op' => 'probe', 'path' => $finalKey]);
    dzn_assert_true($afterDelete['code'] === 0 && ($afterDelete['json']['exists'] ?? true) === false, 'probe after delete must report verified absence');
    $fakeBin = $root . '/bin';
    mkdir($fakeBin, 0700, true);
    $fakeSsh = $fakeBin . '/ssh';
    file_put_contents($fakeSsh, <<<'SH'
#!/bin/sh
for last in "$@"; do :; done
export SSH_ORIGINAL_COMMAND="$last"
exec python3 "$DZN_TEST_PI_HELPER"
SH
    );
    chmod($fakeSsh, 0700);
    $legacyHelper = $root . '/legacy-pi-helper.py';
    file_put_contents($legacyHelper, <<<'PYHELPER'
import base64, json, os, sys
payload = json.loads(base64.urlsafe_b64decode(os.environ['SSH_ORIGINAL_COMMAND'].split(' ', 1)[1] + '==').decode())
op = payload.get('op')
if op == 'delete':
    os.unlink(os.path.join(os.environ['DZN_ARCHIVE_ROOT'], payload['path']))
    print(json.dumps({'ok': True, 'receipt': 'legacy'}))
    sys.exit(0)
print('archive_operation_invalid', file=sys.stderr)
sys.exit(1)
PYHELPER
    );
    $oldPath = getenv('PATH');
    $oldHelperEnv = getenv('DZN_TEST_PI_HELPER');
    putenv('PATH=' . $fakeBin . ':' . (string) $oldPath);
    putenv('DZN_ARCHIVE_ROOT=' . $archiveRoot);
    putenv('DZN_ARCHIVE_MARKER=' . $marker);
    try {
        $adapterConfig = dzn_config($root, [
            'archive_root' => $archiveRoot, 'archive_mount_marker' => $marker,
            'archive_node_identity' => 'mbox-test-node', 'archive_ssh_host' => 'fakehost',
            'archive_ssh_user' => 'dzn-archive', 'archive_ssh_key' => $root . '/id',
            'archive_ssh_known_hosts' => '',
        ]);
        $adapter = new RsyncArchiveAdapter($adapterConfig);
        $adapterContent = 'adapter-pi-content';
        $adapterSha = hash('sha256', $adapterContent);
        $adapterBytes = strlen($adapterContent);
        $adapterKey = $lesson . '/' . $uid . '/1/' . $adapterSha . '.mp4';
        if (!is_dir($archiveRoot . '/' . dirname($adapterKey))) mkdir($archiveRoot . '/' . dirname($adapterKey), 0700, true);
        $adapterPath = $archiveRoot . '/' . $adapterKey;
        file_put_contents($adapterPath, $adapterContent);
        clearstatcache(true, $adapterPath);
        $st = stat($adapterPath);
        $adapterReceipt = 'dev=' . $st['dev'] . ';ino=' . $st['ino'] . ';size=' . $st['size'] . ';mtime=' . $st['mtime'];
        putenv('DZN_TEST_PI_HELPER=' . $legacyHelper);
        $basePairRefused = false;
        try { $adapter->delete($adapterKey, time() + 60, $adapterSha, $adapterBytes, $adapterReceipt); } catch (Throwable $error) { $basePairRefused = true; }
        dzn_assert_true($basePairRefused && is_file($adapterPath), 'actual recorder adapter against base Pi helper must fail before unlink');
        putenv('DZN_TEST_PI_HELPER=' . $helper);
        $adapterDelete = $adapter->delete($adapterKey, time() + 60, $adapterSha, $adapterBytes, $adapterReceipt);
        dzn_assert_true(($adapterDelete['deleted'] ?? false) === true && !is_file($adapterPath), 'actual recorder adapter against current Pi helper must delete after identity and deadline checks');
    } finally {
        putenv('PATH=' . (string) $oldPath);
        if ($oldHelperEnv === false) putenv('DZN_TEST_PI_HELPER'); else putenv('DZN_TEST_PI_HELPER=' . $oldHelperEnv);
    }
    echo "Pi helper fresh tree and destructive boundary: PASS\n";
} finally { dzn_cleanup($root); }

// 32. Ten older ambiguous no-permit archive rows fail visibly and cannot starve healthy deletion work.
$root = dzn_tmp('ambiguous-queue');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $lessonPrefix = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    $ambiguousIds = [];
    for ($i = 0; $i < 10; $i++) {
        $fakeUid = Support::uid();
        $job = $repo->jobCreate(dzn_start_payload($fakeUid));
        dzn_assert_true($repo->jobUpdate($fakeUid, (int) $job['version'], ['state' => 'archived']), 'ambiguous job fixture must apply');
        $fakeSha = hash('sha256', 'ambiguous-' . $i);
        $objectKey = $lessonPrefix . '/' . $fakeUid . '/1/' . $fakeSha . '.mp4';
        $archiveParent = $config->get('archive_root') . '/' . $lessonPrefix . '/' . $fakeUid . '/1';
        if (!is_dir($archiveParent)) mkdir($archiveParent, 0700, true);
        $storage->ensureDirectory($storage->readyDirectory($fakeUid, 1));
        $repo->assetUpsert([
            'recording_uid' => $fakeUid, 'content_version' => 1, 'path_relative' => $fakeUid . '/1/' . $fakeSha . '.mp4',
            'state' => 'verified', 'bytes' => 10, 'sha256' => $fakeSha, 'duration_ms' => 1000, 'width' => 1, 'height' => 1,
            'video_codec' => 'h264', 'audio_codec' => 'aac', 'video_streams' => 1, 'audio_streams' => 1,
            'sync_offset_ms' => 0, 'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $repo->confirmation([
            'recording_uid' => $fakeUid, 'content_version' => 1, 'source_bytes' => 10, 'destination_bytes' => 10,
            'source_sha256' => $fakeSha, 'destination_sha256' => $fakeSha, 'archive_node_identity' => 'mbox-test-node',
            'destination_object_key' => $objectKey, 'durable_commit_receipt' => 'dev=1;ino=2;size=10;mtime=1',
            'confirmation_signature' => hash('sha256', 'ambiguous-sig-' . $i), 'confirmation_time' => gmdate('Y-m-d H:i:s'),
        ]);
        $row = $repo->deletionCreate($fakeUid, 1, true);
        $db->execute("UPDATE deletion_jobs SET operation_phase='archive_prepared',operation_authorisation_id=NULL,attempts=7,max_attempts=8,state='pending',available_at=? WHERE id=?", [$db->now(), (int) $row['id']]);
        $ambiguousIds[] = $fakeUid;
    }
    $healthyUid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($healthyUid), hash('sha256', 'ambiguous-healthy-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $healthyAsset = $repo->asset($healthyUid, 1);
    $healthySource = $storage->readyPath($healthyUid, 1, (string) $healthyAsset['sha256']);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(false, false);
    foreach ($ambiguousIds as $fakeUid) {
        $row = $repo->deletion($fakeUid, 1);
        dzn_assert_true(($row['state'] ?? '') === 'failed' && str_contains((string) ($row['last_error'] ?? ''), 'recording_archive_authorisation_missing'), 'ambiguous archive row must fail visibly and boundedly');
    }
    dzn_assert_true(is_file($healthySource) && ($repo->deletion($healthyUid, 1)['state'] ?? '') === 'pending', 'healthy row behind ambiguous batch must remain pending after first pass');
    $worker3 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker3->runOnce(false, false);
    dzn_assert_true(!is_file($healthySource) && ($repo->deletion($healthyUid, 1)['state'] ?? '') === 'completed', 'healthy deletion work must complete behind failed ambiguous rows');
    echo "Ambiguous queue starvation guard: PASS\n";
} finally { dzn_cleanup($root); }

// 33. Source recovery without persisted authorization or with an unavailable source directory never emits a deletion receipt.
$root = dzn_tmp('source-missing-permit');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'source-missing-permit-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    @unlink($source);
    $db->execute("UPDATE deletion_jobs SET operation_phase='source_prepared',operation_authorisation_id=NULL,attempts=7,max_attempts=8,state='pending',available_at=? WHERE recording_uid=?", [$db->now(), $uid]);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'failed' && str_contains((string) ($row['last_error'] ?? ''), 'recording_source_authorisation_missing'), 'source recovery without permit must fail visibly');
    dzn_assert_true(($row['operation_phase'] ?? '') === 'source_prepared' && ($repo->asset($uid, 1)['state'] ?? '') !== 'deleted' && ($repo->job($uid)['state'] ?? '') !== 'archived_vps_deleted' && (int) $db->scalar("SELECT COUNT(*) FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]) === 0, 'source recovery without permit must not emit deletion evidence');
    echo "Source recovery permit requirement: PASS\n";
} finally { dzn_cleanup($root); }

$root = dzn_tmp('source-parent-unavailable');
try {
    [$config, $db, $repo, $storage, $client] = dzn_environment($root);
    $uid = Support::uid();
    dzn_command($client, 'start', dzn_start_payload($uid), hash('sha256', 'source-parent-start'), 'recording_requested');
    $worker = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker->runOnce(true, true);
    $asset = $repo->asset($uid, 1);
    $source = $storage->readyPath($uid, 1, (string) $asset['sha256']);
    @unlink($source);
    @rmdir(dirname($source));
    $db->execute("UPDATE deletion_jobs SET operation_phase='source_prepared',operation_authorisation_id=?,attempts=7,max_attempts=8,state='pending',available_at=? WHERE recording_uid=?", [str_repeat('a', 32), $db->now(), $uid]);
    $worker2 = dzn_worker($config, $repo, $storage, new FakeEgress(3000), new LocalArchiveAdapter($config), $client);
    $worker2->runOnce(false, false);
    $row = $repo->deletion($uid, 1);
    dzn_assert_true(($row['state'] ?? '') === 'failed' && str_contains((string) ($row['last_error'] ?? ''), 'recording_source_probe_unavailable'), 'unavailable source directory must be a storage error, not deletion evidence');
    dzn_assert_true(($repo->asset($uid, 1)['state'] ?? '') !== 'deleted' && ($repo->job($uid)['state'] ?? '') !== 'archived_vps_deleted' && (int) $db->scalar("SELECT COUNT(*) FROM service_outbox WHERE event_type='source_deleted' AND recording_uid=?", [$uid]) === 0, 'unavailable source parent must not produce a deletion receipt');
    echo "Unavailable source parent fail-closed: PASS\n";
} finally { dzn_cleanup($root); }

// 16. Existing SQLite databases migrate concurrently without duplicate-column failure.
$root = dzn_tmp('schema-migrate');
try {
    $path = $root . '/recorder.sqlite';
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE recording_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, uid TEXT NOT NULL, recording_uid TEXT NOT NULL UNIQUE, content_version INTEGER NOT NULL, lesson_id INTEGER NOT NULL, lesson_uid TEXT NOT NULL, schedule_version_id INTEGER NOT NULL, schedule_version_uid TEXT NOT NULL, room_name TEXT NOT NULL DEFAULT '', teacher_id INTEGER NOT NULL, teacher_uid TEXT NOT NULL, student_id INTEGER NOT NULL, student_uid TEXT NOT NULL, provider TEXT NOT NULL, provider_egress_id TEXT NULL, state TEXT NOT NULL, authorisation_evidence_id INTEGER NOT NULL, authorisation_digest TEXT NOT NULL, scheduled_duration_seconds INTEGER NOT NULL, capture_mode TEXT NOT NULL, layout TEXT NOT NULL, watermark_required INTEGER NOT NULL, legal_hold_state TEXT NOT NULL DEFAULT 'none', last_error TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("INSERT INTO recording_jobs (uid,recording_uid,content_version,lesson_id,lesson_uid,schedule_version_id,schedule_version_uid,room_name,teacher_id,teacher_uid,student_id,student_uid,provider,state,authorisation_evidence_id,authorisation_digest,scheduled_duration_seconds,capture_mode,layout,watermark_required,legal_hold_state,created_at,updated_at,version) VALUES ('u1','01ARZ3NDEKTSV4RRFFQ69G5FAV',1,1,'l1',1,'s1','',1,'t1',1,'st1','livekit','recording_requested',1,'digest',60,'room_composite','dzn-two-person',1,'none','2026-01-01 00:00:00','2026-01-01 00:00:00',1)");
    $pdo->exec("CREATE TABLE deletion_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, recording_uid TEXT NOT NULL, content_version INTEGER NOT NULL, delete_archive INTEGER NOT NULL DEFAULT 0, state TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 8, available_at TEXT NOT NULL, lease_token_digest TEXT NULL, lease_expires_at TEXT NULL, last_error TEXT NULL, source_device TEXT NULL, source_inode TEXT NULL, deletion_receipt TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1, UNIQUE(recording_uid, content_version))");
    $pdo->exec("INSERT INTO deletion_jobs (recording_uid,content_version,state,available_at,created_at,updated_at) VALUES ('01ARZ3NDEKTSV4RRFFQ69G5FAV',1,'pending','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
    $pdo = null;
    $processes = [];
    $outputs = [];
    for ($i = 0; $i < 2; $i++) {
        $outputs[$i] = [$root . '/migrate-' . $i . '.out', $root . '/migrate-' . $i . '.err'];
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/schema-migrate-worker.php') . ' ' . escapeshellarg($root);
        $processes[$i] = proc_open($cmd, [1 => ['file', $outputs[$i][0], 'w'], 2 => ['file', $outputs[$i][1], 'w']], $pipes);
    }
    foreach ($processes as $i => $process) {
        $code = proc_close($process);
        dzn_assert_true($code === 0, 'concurrent SQLite migration worker must succeed: ' . trim((string) @file_get_contents($outputs[$i][1])));
    }
    $pdo = new PDO('sqlite:' . $path);
    $columns = $pdo->query('PRAGMA table_info(recording_jobs)')->fetchAll(PDO::FETCH_ASSOC);
    $hasHoldVersion = false;
    foreach ($columns as $column) if (($column['name'] ?? '') === 'legal_hold_version') $hasHoldVersion = true;
    dzn_assert_true($hasHoldVersion, 'existing SQLite database must gain legal_hold_version');
    $row = $pdo->query("SELECT legal_hold_version FROM recording_jobs WHERE recording_uid='01ARZ3NDEKTSV4RRFFQ69G5FAV'")->fetch(PDO::FETCH_ASSOC);
    dzn_assert_true(is_array($row) && (int) ($row['legal_hold_version'] ?? -1) === 0, 'existing recording job row must survive migration with default hold version');
    $deletionColumns = [];
    foreach ($pdo->query('PRAGMA table_info(deletion_jobs)')->fetchAll(PDO::FETCH_ASSOC) as $column) $deletionColumns[(string) ($column['name'] ?? '')] = true;
    foreach (['resume_requested', 'operation_phase', 'source_size', 'source_sha256', 'archive_object_key', 'operation_authorisation_id', 'operation_source_missing'] as $column) dzn_assert_true(isset($deletionColumns[$column]), 'existing SQLite deletion_jobs must gain ' . $column);
    $deletionRow = $pdo->query("SELECT operation_phase,resume_requested FROM deletion_jobs WHERE recording_uid='01ARZ3NDEKTSV4RRFFQ69G5FAV'")->fetch(PDO::FETCH_ASSOC);
    dzn_assert_true(is_array($deletionRow) && (string) ($deletionRow['operation_phase'] ?? 'x') === '' && (int) ($deletionRow['resume_requested'] ?? -1) === 0, 'existing deletion row must survive migration with default intent fields');
    echo "Existing SQLite schema migration race: PASS\n";
} finally { dzn_cleanup($root); }

echo "Recorder/archiver resilience: PASS\n";
