<?php
declare(strict_types=1);

namespace Delnavazan\Recorder;

use Delnavazan\Recorder\Archive\ArchivePort;
use Delnavazan\Recorder\Archive\ConfirmationSigner;
use Delnavazan\Recorder\Media\MediaVerifier;
use Delnavazan\Recorder\Provider\EgressPort;
use Delnavazan\Recorder\Storage\StorageLayout;

/**
 * Durable recorder/archiver worker.
 *
 * All provider and transfer work runs outside a web request. Every queue is database-leased and
 * restart-recoverable. A failure keeps the complete VPS copy and the queue entry; deletion happens
 * only after an independently verified archive confirmation and every legal/identity gate.
 */
final class Worker {
    private WordPressClient $wordpress;
    private ConfirmationSigner $confirmations;
    private SystemMetrics $metrics;
    private ?int $lastHealthSent = null;
    public array $stats = [];

    public function __construct(
        private Config $config,
        private Repository $repository,
        private StorageLayout $storage,
        private EgressPort $egress,
        private ArchivePort $archive,
        private MediaVerifier $verifier,
        private Clock $clock,
        ?WordPressClient $wordpress = null,
        ?ConfirmationSigner $confirmations = null,
    ) {
        $this->wordpress = $wordpress ?? new WordPressClient($config);
        $this->metrics = new SystemMetrics($config);
        if ($confirmations) {
            $this->confirmations = $confirmations;
        } else {
            $secret = (string) $config->get('archive_signing_secret');
            $this->confirmations = new ConfirmationSigner(strlen($secret) >= 32 ? $secret : $config->requireSecret('wordpress_service_secret'));
        }
        $this->stats = [];
    }

    public function runOnce(bool $pull = true, bool $skipDeletions = false): array {
        $this->stats = ['pulled' => 0, 'leases_recovered' => $this->repository->recoverExpiredLeases(), 'inbox_completed' => 0, 'inbox_failed' => 0, 'reconciled' => 0, 'transfers' => 0, 'transfer_failures' => 0, 'deletions' => 0, 'deletions_paused' => 0, 'deletions_parked' => 0, 'deletions_requeued' => 0, 'deletion_lease_lost' => 0, 'deletion_failures' => 0, 'outbox_sent' => 0, 'outbox_failed' => 0];
        if ($pull && $this->wordpress->configured()) {
            try { $this->stats['pulled'] = $this->pullCommands(); } catch (\Throwable $error) { $this->stats['pull_failed'] = Support::safeReason($error->getMessage()); }
        }
        $this->processInbox();
        $this->reconcileActive();
        $this->processTransfers();
        if (!$skipDeletions) $this->processDeletions();
        $this->sendOutbox();
        $this->sendHealth();
        return $this->stats;
    }

    public function pullCommands(): int {
        $commands = $this->wordpress->pull(20);
        $stored = 0;
        foreach ($commands as $envelope) {
            if (!is_array($envelope)) continue;
            $verified = Signer::verify($envelope, $this->config->requireSecret('wordpress_service_secret'), 'recording-service-command', $this->clock->now());
            $payload = $verified['payload'];
            if ((string) ($payload['payload_digest'] ?? '') !== Support::payloadDigest((array) ($payload['payload'] ?? []))) throw new \RuntimeException('recording_command_digest_mismatch');
            $this->repository->inboxStore($envelope, $payload);
            $stored++;
        }
        return $stored;
    }

    private function processInbox(): void {
        foreach ($this->repository->inboxClaim(20) as $row) {
            $tokenDigest = Support::digest((string) $row['_lease_token']);
            $completionKey = $this->eventKey('command_completed|' . $row['idempotency_key']);
            try {
                // A crash after persisting the completion acknowledgement but before closing the
                // inbox lease must not re-execute the handler or rebuild a conflicting payload.
                $existingAcknowledgement = $this->repository->outboxByIdempotencyKey($completionKey);
                if ($existingAcknowledgement) {
                    $this->repository->inboxComplete((int) $row['id'], $tokenDigest);
                    $this->stats['inbox_completed']++;
                    continue;
                }
                $payload = json_decode((string) $row['payload_json'], true);
                if (!is_array($payload)) throw new \RuntimeException('recording_command_payload_invalid');
                match ((string) $row['command_type']) {
                    'start' => $this->handleStart($payload),
                    'stop' => $this->handleStop($payload),
                    'reconcile' => $this->handleReconcile($payload),
                    'transfer', 'transfer_retry' => $this->handleTransferCommand($payload),
                    'archive_verification' => $this->handleArchiveVerification($payload),
                    'source_deletion' => $this->handleDeletionCommand($payload),
                    'withdrawal_disposition' => $this->handleWithdrawal($payload),
                    default => throw new \RuntimeException('recording_command_type_unsupported'),
                };
                $recordingUid = (string) ($payload['recording_uid'] ?? '');
                // Completion is acknowledged by durable command identity, not by lease: duplicate
                // pulls reuse this inbox row and never execute the command twice; WordPress accepts
                // the acknowledgement after requeue or re-lease and ignores cancelled commands.
                $this->outboxEnqueue('command_completed', $recordingUid, (int) ($payload['content_version'] ?? 1), [
                    'event' => 'command_completed', 'recording_uid' => $recordingUid,
                    'content_version' => (int) ($payload['content_version'] ?? 1),
                    'command_idempotency_key' => (string) $row['idempotency_key'], 'result_code' => 'completed',
                    'completion_basis' => 'command_identity',
                    'idempotency_key' => $completionKey,
                    'source' => 'recorder', 'occurred_at' => $this->now(),
                ], $completionKey);
                $this->repository->inboxComplete((int) $row['id'], $tokenDigest);
                $this->stats['inbox_completed']++;
            } catch (\Throwable $error) {
                if (getenv('DZN_RECORDER_DEBUG')) fwrite(STDERR, 'inbox error: ' . get_class($error) . ' ' . $error->getMessage() . ' @ ' . $error->getFile() . ':' . $error->getLine() . "\n");
                $this->repository->inboxRetry((int) $row['id'], $tokenDigest, $error->getMessage(), (int) $row['max_attempts']);
                $this->stats['inbox_failed']++;
            }
        }
    }

    private function handleStart(array $payload): void {
        if ($this->emergencyStopActive()) throw new \RuntimeException('recording_emergency_stop_active');
        $resource = $this->metrics->admission();
        if (!$resource['allowed']) throw new \RuntimeException('recording_' . $resource['reason']);
        $check = $this->storage->canAccept();
        if (!$check['ok']) throw new \RuntimeException('recording_' . $check['reason']);
        $job = $this->repository->jobCreate($payload);
        if (in_array((string) $job['state'], ['recording_active', 'recording_finalising', 'recording_verified', 'awaiting_archive', 'archived', 'archived_vps_deleted'], true)) return;
        $this->storage->ensure();
        $path = $this->storage->tmpCapturePath((string) $job['recording_uid'], (int) $job['content_version']);
        $started = $this->egress->start([
            'recording_uid' => $job['recording_uid'], 'content_version' => (int) $job['content_version'],
            'room_name' => (string) ($payload['room_name'] ?? ''),
            'output_path' => $path, 'layout' => $job['layout'], 'watermark_required' => (bool) $job['watermark_required'],
        ]);
        if (!$this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], ['state' => 'recording_active', 'provider_egress_id' => $started['egress_id']])) {
            throw new \RuntimeException('recording_job_version_conflict');
        }
        $this->repository->providerEventStore((string) $job['recording_uid'], $started['egress_id'], 'egress_started', $this->eventKey('egress_started|' . $job['recording_uid'] . '|' . $job['content_version']), ['status' => $started['status']]);
        $this->outboxEnqueue('egress_started', (string) $job['recording_uid'], (int) $job['content_version'], $this->callbackPayload('egress_started', $job, ['provider_egress_id' => $started['egress_id']]), $this->eventKey('egress_started|' . $job['recording_uid'] . '|' . $job['content_version']));
    }

    private function handleStop(array $payload): void {
        $job = $this->repository->job((string) ($payload['recording_uid'] ?? ''));
        if (!$job) return;
        if ((string) $job['provider_egress_id'] !== '') {
            $this->egress->stop((string) $job['provider_egress_id']);
            $this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], ['state' => 'recording_finalising']);
        } elseif (in_array((string) $job['state'], ['recording_requested', 'recording_active'], true)) {
            $this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], ['state' => 'failed', 'last_error' => 'stop_before_egress_started']);
        }
    }

    private function handleReconcile(array $payload): void {
        $job = $this->repository->job((string) ($payload['recording_uid'] ?? ''));
        if (!$job) return;
        $updated = $this->applyLegalHoldPayload($job, $payload);
        if ($updated === null) return;
        if (isset($payload['legal_hold_state']) && (string) $payload['legal_hold_state'] !== 'active') {
            // A versioned release resumes already-created deletion work even when WordPress
            // has not yet accepted the archive confirmation receipt.
            $existing = $this->repository->deletion((string) $updated['recording_uid'], (int) $updated['content_version']);
            if ($existing) {
                $this->repository->deletionCreate((string) $updated['recording_uid'], (int) $updated['content_version'], $this->deletionFlag($existing['delete_archive'] ?? false), true);
                $updated = $this->repository->job((string) $updated['recording_uid']) ?: $updated;
            }
        }
        $this->reconcileJob($updated);
    }

    /** Apply hold transitions only when their authoritative recording version is not older than the stored one. */
    private function applyLegalHoldPayload(array $job, array $payload): ?array {
        if (!isset($payload['legal_hold_state'])) return $job;
        $desired = (string) $payload['legal_hold_state'] === 'active' ? 'active' : 'none';
        $incoming = (int) ($payload['recording_version'] ?? 0);
        $currentVersion = (int) ($job['legal_hold_version'] ?? 0);
        if ($incoming > 0) {
            if ($incoming < $currentVersion) return null;
            if ($incoming === $currentVersion && (string) $job['legal_hold_state'] !== $desired) {
                throw new \RuntimeException('recording_job_version_conflict');
            }
        } elseif ($currentVersion > 0) {
            // Mixed-version rollout: an unversioned legacy command must not overwrite versioned hold state.
            return null;
        }
        if ($incoming === 0 && (string) $job['legal_hold_state'] === $desired) return $job;
        $fields = ['legal_hold_state' => $desired];
        if ($incoming > 0) $fields['legal_hold_version'] = $incoming;
        if (!$this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], $fields)) {
            throw new \RuntimeException('recording_job_version_conflict');
        }
        return $this->repository->job((string) $job['recording_uid']) ?: $job;
    }

    private function reconcileActive(): void {
        foreach ($this->repository->jobsByState(['recording_requested', 'recording_active', 'recording_finalising']) as $job) {
            try { $this->reconcileJob($job); $this->stats['reconciled']++; }
            catch (\Throwable $error) { $this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], ['last_error' => Support::safeReason($error->getMessage())]); }
        }
    }

    private function reconcileJob(array $job): void {
        $egressId = (string) $job['provider_egress_id'];
        if ($egressId === '') {
            $this->handleStart(['recording_uid' => $job['recording_uid'], 'content_version' => (int) $job['content_version'], 'lesson_id' => (int) $job['lesson_id'], 'lesson_uid' => $job['lesson_uid'], 'schedule_version_id' => (int) $job['schedule_version_id'], 'schedule_version_uid' => $job['schedule_version_uid'], 'teacher_id' => (int) $job['teacher_id'], 'teacher_uid' => $job['teacher_uid'], 'student_id' => (int) $job['student_id'], 'student_uid' => $job['student_uid'], 'provider' => $job['provider'], 'authorisation_evidence_id' => (int) $job['authorisation_evidence_id'], 'authorisation_digest' => $job['authorisation_digest'], 'scheduled_duration_seconds' => (int) $job['scheduled_duration_seconds'], 'room_name' => (string) $job['room_name'], 'capture_mode' => $job['capture_mode'], 'layout' => $job['layout'], 'watermark_required' => (bool) $job['watermark_required']]);
            $job = $this->repository->job((string) $job['recording_uid']) ?: $job;
            $egressId = (string) $job['provider_egress_id'];
        }
        $status = $this->egress->status($egressId);
        $state = (string) $status['status'];
        if ($state === 'active' || $state === 'starting') {
            if ((string) $job['state'] === 'recording_requested') {
                $this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], ['state' => 'recording_active']);
                $this->outboxEnqueue('egress_started', (string) $job['recording_uid'], (int) $job['content_version'], $this->callbackPayload('egress_started', $job, ['provider_egress_id' => $egressId]), $this->eventKey('egress_started|' . $job['recording_uid'] . '|' . $job['content_version']));
            }
            return;
        }
        if ($state === 'ending') {
            if ((string) $job['state'] !== 'recording_finalising') {
                $this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], ['state' => 'recording_finalising']);
                $this->outboxEnqueue('egress_completed', (string) $job['recording_uid'], (int) $job['content_version'], $this->callbackPayload('egress_completed', $job), $this->eventKey('egress_completed|' . $job['recording_uid'] . '|' . $job['content_version']));
            }
            return;
        }
        if (in_array($state, ['failed', 'aborted', 'limit_reached'], true)) {
            $this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], ['state' => 'failed', 'last_error' => 'egress_' . $state]);
            $this->outboxEnqueue('egress_failed', (string) $job['recording_uid'], (int) $job['content_version'], $this->callbackPayload('egress_failed', $job, ['failure_class' => 'egress_' . $state]), $this->eventKey('egress_failed|' . $job['recording_uid'] . '|' . $state));
            return;
        }
        if ($state === 'complete') {
            if ((string) $job['state'] !== 'recording_finalising') {
                $this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], ['state' => 'recording_finalising']);
                $this->outboxEnqueue('egress_completed', (string) $job['recording_uid'], (int) $job['content_version'], $this->callbackPayload('egress_completed', $job), $this->eventKey('egress_completed|' . $job['recording_uid'] . '|' . $job['content_version']));
                $job = $this->repository->job((string) $job['recording_uid']) ?: $job;
            }
            $this->finaliseJob($job, (string) ($status['output_path'] ?? ''));
        }
    }

    private function finaliseJob(array $job, string $outputPath): void {
        $recordingUid = (string) $job['recording_uid'];
        $contentVersion = (int) $job['content_version'];
        $path = $outputPath !== '' && is_file($outputPath) ? $outputPath : $this->storage->tmpCapturePath($recordingUid, $contentVersion);
        try {
            $evidence = $this->verifier->verify($path, (int) $job['scheduled_duration_seconds']);
        } catch (\Throwable $error) {
            if (getenv('DZN_RECORDER_DEBUG')) fwrite(STDERR, 'media error: ' . $error->getMessage() . ' path=' . $path . "\n");
            $this->repository->jobUpdate($recordingUid, (int) $job['version'], ['state' => 'failed', 'last_error' => Support::safeReason($error->getMessage())]);
            $this->outboxEnqueue('media_verified', $recordingUid, $contentVersion, $this->callbackPayload('media_verified', $job, [
                'media' => ['egress_complete' => true, 'file_closed' => false, 'format' => 'mp4', 'video_streams' => 0, 'audio_streams' => 0, 'video_codec' => '', 'audio_codec' => '', 'duration_ms' => 0, 'source_bytes' => 0, 'size_stable' => false, 'sha256' => ''],
                'scheduled_duration_seconds' => (int) $job['scheduled_duration_seconds'],
            ]), $this->eventKey('media_failed|' . $recordingUid . '|' . $contentVersion));
            return;
        }
        $relative = $this->storage->readyRelativePath($recordingUid, $contentVersion, $evidence['sha256']);
        $final = $this->storage->readyPath($recordingUid, $contentVersion, $evidence['sha256']);
        $this->storage->promote($path, $final, $evidence['sha256']);
        $this->repository->assetUpsert([
            'recording_uid' => $recordingUid, 'content_version' => $contentVersion, 'path_relative' => $relative,
            'state' => 'verified', 'bytes' => $evidence['bytes'], 'sha256' => $evidence['sha256'],
            'duration_ms' => $evidence['duration_ms'], 'width' => $evidence['width'], 'height' => $evidence['height'],
            'video_codec' => $evidence['video_codec'], 'audio_codec' => $evidence['audio_codec'],
            'video_streams' => $evidence['video_streams'], 'audio_streams' => $evidence['audio_streams'],
            'sync_offset_ms' => $evidence['sync_offset_ms'], 'verified_at' => $this->clock->now(),
        ]);
        $this->repository->jobUpdate($recordingUid, (int) $job['version'], ['state' => 'recording_verified']);
        $this->outboxEnqueue('egress_completed', $recordingUid, $contentVersion, $this->callbackPayload('egress_completed', $job), $this->eventKey('egress_completed|' . $recordingUid . '|' . $contentVersion));
        $mediaKey = $this->eventKey('media_verified|' . $recordingUid . '|' . $contentVersion . '|' . $evidence['sha256']);
        $mediaPayload = $this->callbackPayload('media_verified', $job, [
            'idempotency_key' => $mediaKey,
            'media' => [
                'egress_complete' => true, 'file_closed' => true, 'format' => 'mp4', 'video_streams' => $evidence['video_streams'],
                'audio_streams' => $evidence['audio_streams'], 'expected_video_streams' => 1, 'expected_audio_streams' => 1,
                'video_codec' => $evidence['video_codec'], 'audio_codec' => $evidence['audio_codec'],
                'duration_ms' => $evidence['duration_ms'], 'width' => $evidence['width'], 'height' => $evidence['height'],
                'source_bytes' => $evidence['bytes'], 'size_stable' => true, 'sha256' => $evidence['sha256'],
                'sync_offset_ms' => $evidence['sync_offset_ms'],
            ],
            'scheduled_duration_seconds' => (int) $job['scheduled_duration_seconds'],
        ]);
        $this->outboxEnqueue('media_verified', $recordingUid, $contentVersion, $mediaPayload, $mediaKey);
        $queuedKey = $this->eventKey('transfer_queued|' . $recordingUid . '|' . $contentVersion);
        $this->outboxEnqueue('transfer_queued', $recordingUid, $contentVersion, $this->callbackPayload('transfer_queued', $job, ['idempotency_key' => $queuedKey]), $queuedKey);
        $objectKey = $this->archive->objectKey((string) $job['lesson_uid'], $recordingUid, $contentVersion, $evidence['sha256']);
        $tempKey = $objectKey . '.part-' . substr(Support::digest($recordingUid . '|' . $contentVersion), 0, 12);
        $this->repository->transferCreate($recordingUid, $contentVersion, $objectKey, $tempKey);
    }

    private function processTransfers(): void {
        foreach ($this->repository->transferClaim(10) as $transfer) {
            $tokenDigest = Support::digest((string) $transfer['_lease_token']);
            $recordingUid = (string) $transfer['recording_uid'];
            $contentVersion = (int) $transfer['content_version'];
            $startedAt = $this->dbNow();
            try {
                $asset = $this->repository->asset($recordingUid, $contentVersion);
                $job = $this->repository->job($recordingUid);
                if (!$asset || !$job || (string) $asset['state'] !== 'verified') throw new \RuntimeException('recording_source_not_verified');
                $identity = $this->archive->identity();
                if (!$identity['mounted']) throw new \RuntimeException('archive_mount_absent');
                if ((int) $identity['free_bytes'] < (int) $this->config->get('archive_min_free_bytes')) throw new \RuntimeException('archive_storage_below_threshold');
                $source = $this->storage->readyPath($recordingUid, $contentVersion, (string) $asset['sha256']);
                $check = $this->storage->sizeAndDigest($source);
                if (!hash_equals((string) $asset['sha256'], $check['sha256']) || (int) $asset['bytes'] !== $check['bytes']) throw new \RuntimeException('recording_source_identity_changed');
                $transferStartedKey = $this->eventKey('transfer_started|' . $recordingUid . '|' . $contentVersion);
                $this->outboxEnqueue('transfer_started', $recordingUid, $contentVersion, $this->callbackPayload('transfer_started', $job, ['archive_node_identity' => $identity['identity'], 'idempotency_key' => $transferStartedKey]), $transferStartedKey);
                $result = $this->archive->transfer($source, (string) $transfer['archive_object_key'], (string) $asset['sha256'], (string) $transfer['destination_temp_key']);
                $verified = $this->archive->verify((string) $transfer['archive_object_key'], (string) $asset['sha256'], (int) $asset['bytes']);
                $confirmation = [
                    'recording_uid' => $recordingUid, 'content_version' => $contentVersion,
                    'source_bytes' => (int) $asset['bytes'], 'destination_bytes' => $verified['bytes'],
                    'source_sha256' => (string) $asset['sha256'], 'destination_sha256' => $verified['sha256'],
                    'archive_node_identity' => $identity['identity'], 'destination_object_key' => (string) $transfer['archive_object_key'],
                    'durable_commit_receipt' => $verified['receipt'], 'confirmation_time' => $this->dbNow(),
                ];
                $confirmation['confirmation_signature'] = $this->confirmations->sign($confirmation);
                $this->repository->confirmation($confirmation);
                $this->repository->transferUpdate((int) $transfer['id'], (int) $transfer['version'], ['state' => 'archived', 'last_error' => null]);
                $this->repository->jobUpdate($recordingUid, (int) $job['version'], ['state' => 'archived']);
                $this->repository->transferAttempt((int) $transfer['id'], (int) $transfer['attempts'], $startedAt, $this->dbNow(), $result['idempotent'] ? 'idempotent' : 'verified', $verified['bytes']);
                $transferVerifiedKey = $this->eventKey('transfer_verified|' . $recordingUid . '|' . $contentVersion . '|' . $verified['sha256']);
                $this->outboxEnqueue('transfer_verified', $recordingUid, $contentVersion, $this->callbackPayload('transfer_verified', $job, ['idempotency_key' => $transferVerifiedKey, 'bytes' => $verified['bytes'], 'sha256' => $verified['sha256'], 'archive_node_identity' => $identity['identity'], 'destination_object_key' => $transfer['archive_object_key']]), $transferVerifiedKey);
                $this->outboxEnqueue('archive_confirmed', $recordingUid, $contentVersion, [
                    'event' => 'archive_confirmed', 'recording_uid' => $recordingUid, 'content_version' => $contentVersion,
                    'confirmation' => $confirmation, 'idempotency_key' => $this->eventKey('archive_confirmed|' . $recordingUid . '|' . $contentVersion . '|' . $verified['sha256']),
                    'source' => 'recorder', 'occurred_at' => $this->now(),
                ], $this->eventKey('archive_confirmed|' . $recordingUid . '|' . $contentVersion . '|' . $verified['sha256']));
                $this->repository->deletionCreate($recordingUid, $contentVersion, false);
                $this->stats['transfers']++;
            } catch (\Throwable $error) {
                $this->stats['transfer_failures']++;
                $attempts = (int) $transfer['attempts'];
                $max = (int) $transfer['max_attempts'];
                $state = $attempts >= $max ? 'failed' : 'pending';
                $delay = min(3600, 15 * (2 ** max(0, $attempts - 1)));
                $this->repository->transferUpdate((int) $transfer['id'], (int) $transfer['version'], ['state' => $state, 'available_at' => gmdate('Y-m-d H:i:s', $this->clock->now() + $delay), 'last_error' => Support::safeReason($error->getMessage()), 'lease_token_digest' => null, 'lease_expires_at' => null]);
                $this->repository->transferAttempt((int) $transfer['id'], $attempts, $startedAt, $this->dbNow(), 'failed', null, Support::safeReason($error->getMessage()));
                $job = $this->repository->job($recordingUid);
                if ($job) { $failedKey = $this->eventKey('transfer_failed|' . $recordingUid . '|' . $contentVersion . '|' . $attempts); $this->outboxEnqueue('transfer_failed', $recordingUid, $contentVersion, $this->callbackPayload('transfer_failed', $job, ['idempotency_key' => $failedKey, 'failure_class' => Support::safeReason($error->getMessage()), 'attempt' => $attempts]), $failedKey); }
            }
        }
    }

    private function processDeletions(): void {
        $this->stats['deletions_parked'] = $this->repository->parkHeldDeletions();
        foreach ($this->repository->deletionClaim(10) as $deletion) {
            $tokenDigest = Support::digest((string) $deletion['_lease_token']);
            $deletionId = (int) $deletion['id'];
            $version = (int) $deletion['version'];
            $recordingUid = (string) $deletion['recording_uid'];
            $contentVersion = (int) $deletion['content_version'];
            $phaseAtStart = (string) ($deletion['operation_phase'] ?? '');
            $deleteArchiveAtStart = $this->deletionFlag($deletion['delete_archive'] ?? false);
            $receiptOnlyMode = $phaseAtStart === 'archive_prepared'
                || ($phaseAtStart === 'source_deleted' && !$deleteArchiveAtStart)
                || $phaseAtStart === 'source_prepared';
            try {
                $job = $this->repository->job($recordingUid);
                $asset = $this->repository->asset($recordingUid, $contentVersion);
                $confirmation = $this->repository->confirmationFor($recordingUid, $contentVersion);
                if (!$job || !$asset || !$confirmation) throw new \RuntimeException('recording_archive_confirmation_required');
                $sha = (string) $asset['sha256'];
                $bytes = (int) $asset['bytes'];
                if (!hash_equals($sha, (string) $confirmation['destination_sha256']) || !hash_equals($sha, (string) $confirmation['source_sha256']) || $bytes !== (int) $confirmation['destination_bytes']) {
                    throw new \RuntimeException('recording_archive_identity_mismatch');
                }
                $relative = (string) $asset['path_relative'];
                if (preg_match('#^[0-9A-HJKMNP-TV-Z]{26}/[0-9]+/[a-f0-9]{64}\.mp4$#D', $relative) !== 1) throw new \RuntimeException('recording_source_path_invalid');
                $deleteArchive = $this->deletionFlag($deletion['delete_archive'] ?? false);
                $path = $this->storage->readyRoot() . '/' . $relative;
                $objectKey = (string) $confirmation['destination_object_key'];
                $phase = (string) ($deletion['operation_phase'] ?? '');
                $sourceExists = $this->sourceProbe($path, $relative);
                $legacyMissing = $phase === '' && !$sourceExists;
                $legacyAlreadyDeleted = $legacyMissing && (
                    (string) ($job['state'] ?? '') === 'archived_vps_deleted'
                    || $this->repository->outboxEventExists('source_deleted', $recordingUid, $contentVersion));
                $archiveExists = $this->archive->exists($objectKey);
                if (!($phase === 'archive_prepared' && !$archiveExists)) {
                    $this->archive->verify($objectKey, $sha, $bytes);
                } else {
                    $this->assertArchiveIdentity($confirmation);
                }
                $holdVersion = (int) ($job['legal_hold_version'] ?? 0);
                $holdState = (string) $job['legal_hold_state'];

                if ($legacyMissing) {
                    if (!$legacyAlreadyDeleted) throw new \RuntimeException('recording_source_missing');
                    if (!$deleteArchive) {
                        $legacyAuth = $this->beginDeletionAuthorisation($recordingUid, $contentVersion, $sha, false, $job, false);
                        $holdVersion = (int) $legacyAuth['hold_version'];
                        $holdState = (string) $legacyAuth['hold_state'];
                        $legacyAuthId = (string) $legacyAuth['authorisation_id'];
                        $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $contentVersion, $holdVersion, $holdState, $asset, $confirmation, $path, $legacyAuthId): void {
                            $row = $this->repository->lockDeletionRow($deletionId);
                            if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                            $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                            $lockedJob = $this->repository->lockJob($recordingUid);
                            if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                            $this->assertDeletionHoldAndGeneration($lockedJob, $holdVersion, $holdState);
                            if ((string) ($row['operation_phase'] ?? '') !== '') throw new \RuntimeException('recording_deletion_scope_changed');
                            if ($this->deletionFlag($row['delete_archive'] ?? false)) throw new \RuntimeException('recording_deletion_scope_changed');
                            if (is_file($path) || is_link($path)) throw new \RuntimeException('recording_source_identity_changed');
                            $this->finalizeDeletionLocked($row, $lockedJob, $asset, $confirmation, $tokenDigest, $recordingUid, $contentVersion, false, '', true, $legacyAuthId);
                        });
                        $this->stats['deletions']++;
                        continue;
                    }
                    // Normalize legacy evidenced deletion into the common durable archive path;
                    // never unlink the archive before archive_prepared and a permit are durable.
                    $deletion = $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $deleteArchive, $holdVersion, $holdState, $path, $objectKey, $bytes, $sha): array {
                        $row = $this->repository->lockDeletionRow($deletionId);
                        if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                        $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                        $lockedJob = $this->repository->lockJob($recordingUid);
                        if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                        $this->assertDeletionHoldAndGeneration($lockedJob, $holdVersion, $holdState);
                        if ((string) ($row['operation_phase'] ?? '') !== '') throw new \RuntimeException('recording_deletion_scope_changed');
                        if (!$deleteArchive || !$this->deletionFlag($row['delete_archive'] ?? false)) throw new \RuntimeException('recording_deletion_scope_changed');
                        if (is_file($path) || is_link($path)) throw new \RuntimeException('recording_source_identity_changed');
                        $progress = $this->repository->deletionLeaseProgress($deletionId, $version, $tokenDigest, [
                            'operation_phase' => 'source_deleted', 'operation_source_missing' => true,
                            'source_size' => $bytes, 'source_sha256' => $sha, 'archive_object_key' => $objectKey,
                            'operation_authorisation_id' => null,
                        ]);
                        if (!$progress) throw new \RuntimeException('recording_deletion_lease_lost');
                        return $progress;
                    });
                    $version = (int) $deletion['version'];
                    $phase = 'source_deleted';
                }

                if ($phase === '') {
                    if (!$sourceExists) throw new \RuntimeException('recording_source_missing');
                    $preparedStat = @lstat($path);
                    if (!is_array($preparedStat)) throw new \RuntimeException('recording_source_missing');
                    $root = realpath($this->storage->readyRoot());
                    $real = realpath($path);
                    if (!$root || !$real || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || is_link($path)) throw new \RuntimeException('recording_source_path_invalid');
                    if ((int) $preparedStat['size'] !== $bytes || !hash_equals($sha, (string) hash_file('sha256', $path))) throw new \RuntimeException('recording_source_identity_changed');
                    $prepared = $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $deleteArchive, $holdVersion, $holdState, $path, $preparedStat, $objectKey, $sha, $bytes): array {
                        $row = $this->repository->lockDeletionRow($deletionId);
                        if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                        $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                        $lockedJob = $this->repository->lockJob($recordingUid);
                        if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                        $this->assertDeletionHoldAndGeneration($lockedJob, $holdVersion, $holdState);
                        if ((string) ($row['operation_phase'] ?? '') !== '') throw new \RuntimeException('recording_deletion_scope_changed');
                        if ($this->deletionFlag($row['delete_archive'] ?? false) !== $deleteArchive) throw new \RuntimeException('recording_deletion_scope_changed');
                        $currentStat = @lstat($path);
                        if (!is_array($currentStat)) throw new \RuntimeException('recording_source_missing');
                        if ((string) $currentStat['dev'] !== (string) $preparedStat['dev'] || (string) $currentStat['ino'] !== (string) $preparedStat['ino'] || (int) $currentStat['size'] !== (int) $preparedStat['size']) {
                            throw new \RuntimeException('recording_source_identity_changed');
                        }
                        $progress = $this->repository->deletionLeaseProgress($deletionId, $version, $tokenDigest, [
                            'operation_phase' => 'source_prepared',
                            'source_device' => (string) $preparedStat['dev'],
                            'source_inode' => (string) $preparedStat['ino'],
                            'source_size' => $bytes,
                            'source_sha256' => $sha,
                            'archive_object_key' => $objectKey,
                        ]);
                        if (!$progress) throw new \RuntimeException('recording_deletion_lease_lost');
                        return $progress;
                    });
                    $deletion = $prepared;
                    $version = (int) $deletion['version'];
                    $phase = 'source_prepared';
                }

                if ($phase === 'source_prepared') {
                    $sourceExists = $this->sourceProbe($path, $relative);
                    if ($sourceExists) {
                        $sourceJob = $this->repository->job($recordingUid) ?: $job;
                        $sourceAuth = $this->beginDeletionAuthorisation($recordingUid, $contentVersion, $sha, $deleteArchive, $sourceJob, true);
                        $holdVersion = (int) $sourceAuth['hold_version'];
                        $holdState = (string) $sourceAuth['hold_state'];
                        $authExpires = (int) $sourceAuth['expires_at'];
                        $sourceAuthId = (string) $sourceAuth['authorisation_id'];
                        $receiptOnlyMode = true;
                        $deletion = $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $deleteArchive, $holdVersion, $holdState, $sourceAuthId): array {
                            $row = $this->repository->lockDeletionRow($deletionId);
                            if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                            $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                            $lockedJob = $this->repository->lockJob($recordingUid);
                            if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                            $this->assertDeletionHoldAndGeneration($lockedJob, $holdVersion, $holdState);
                            if ((string) ($row['operation_phase'] ?? '') !== 'source_prepared') throw new \RuntimeException('recording_deletion_scope_changed');
                            if ($this->deletionFlag($row['delete_archive'] ?? false) !== $deleteArchive) throw new \RuntimeException('recording_deletion_scope_changed');
                            $progress = $this->repository->deletionLeaseProgress($deletionId, $version, $tokenDigest, ['operation_authorisation_id' => $sourceAuthId]);
                            if (!$progress) throw new \RuntimeException('recording_deletion_lease_lost');
                            return $progress;
                        });
                        $version = (int) $deletion['version'];
                        $deletion = $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $contentVersion, $deleteArchive, $holdVersion, $holdState, $path, $relative, $authExpires): array {
                            $row = $this->repository->lockDeletionRow($deletionId);
                            if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                            $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                            $lockedJob = $this->repository->lockJob($recordingUid);
                            if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                            $this->assertDeletionHoldAndGeneration($lockedJob, $holdVersion, $holdState);
                            if ((string) ($row['operation_phase'] ?? '') !== 'source_prepared') throw new \RuntimeException('recording_deletion_scope_changed');
                            if ($this->deletionFlag($row['delete_archive'] ?? false) !== $deleteArchive) throw new \RuntimeException('recording_deletion_scope_changed');
                            if ($this->clock->now() > $authExpires) throw new \RuntimeException('recording_deletion_authorisation_expired');
                            $asset = $this->repository->asset($recordingUid, $contentVersion);
                            if (!$asset) throw new \RuntimeException('recording_archive_confirmation_required');
                            $this->unlinkPreparedSource($path, $relative, $row, $this->rowHash($row, $asset), $asset, $authExpires);
                            $progress = $this->repository->deletionLeaseProgress($deletionId, $version, $tokenDigest, ['operation_phase' => 'source_deleted']);
                            if (!$progress) throw new \RuntimeException('recording_deletion_lease_lost');
                            return $progress;
                        });
                    } else {
                        $deletion = $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $deleteArchive, $path, $relative, $bytes, $sha): array {
                            $row = $this->repository->lockDeletionRow($deletionId);
                            if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                            $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                            $lockedJob = $this->repository->lockJob($recordingUid);
                            if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                            if ((string) ($row['operation_phase'] ?? '') !== 'source_prepared') throw new \RuntimeException('recording_deletion_scope_changed');
                            if ($this->deletionFlag($row['delete_archive'] ?? false) !== $deleteArchive) throw new \RuntimeException('recording_deletion_scope_changed');
                            $permit = (string) ($row['operation_authorisation_id'] ?? '');
                            if (preg_match('/^[a-f0-9]{32}$/D', $permit) !== 1) throw new \RuntimeException('recording_source_authorisation_missing');
                            if ((string) ($row['source_device'] ?? '') === '' || (string) ($row['source_inode'] ?? '') === ''
                                || (int) ($row['source_size'] ?? -1) !== $bytes || (string) ($row['source_sha256'] ?? '') !== $sha) {
                                throw new \RuntimeException('recording_source_identity_changed');
                            }
                            if ($this->sourceProbe($path, $relative)) throw new \RuntimeException('recording_source_identity_changed');
                            $progress = $this->repository->deletionLeaseProgress($deletionId, $version, $tokenDigest, ['operation_phase' => 'source_deleted']);
                            if (!$progress) throw new \RuntimeException('recording_deletion_lease_lost');
                            return $progress;
                        });
                    }
                    $version = (int) $deletion['version'];
                    $phase = 'source_deleted';
                }
                if (in_array($phase, ['source_deleted', 'archive_prepared'], true) && (is_file($path) || is_link($path))) {
                    throw new \RuntimeException('recording_source_identity_changed');
                }
                $currentRow = $this->repository->deletionById($deletionId) ?: $deletion;
                $currentJob = $this->repository->job($recordingUid) ?: $job;
                if ($this->deletionFlag($currentRow['delete_archive'] ?? false) !== $deleteArchive) throw new \RuntimeException('recording_deletion_scope_changed');
                $phase = (string) ($currentRow['operation_phase'] ?? '');

                if (!$deleteArchive) {
                    if ($phase !== 'source_deleted') throw new \RuntimeException('recording_deletion_scope_changed');
                    // Source cleanup is already complete: record its receipt under the original
                    // permit even if a legal hold has since been applied. No destructive action occurs.
                    $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $contentVersion, $asset, $confirmation, $path, $relative): void {
                        $row = $this->repository->lockDeletionRow($deletionId);
                        if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                        $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                        $lockedJob = $this->repository->lockJob($recordingUid);
                        if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                        if ((string) ($row['operation_phase'] ?? '') !== 'source_deleted') throw new \RuntimeException('recording_deletion_scope_changed');
                        if ($this->deletionFlag($row['delete_archive'] ?? false)) throw new \RuntimeException('recording_deletion_scope_changed');
                        $permit = (string) ($row['operation_authorisation_id'] ?? '');
                        if (preg_match('/^[a-f0-9]{32}$/D', $permit) !== 1) throw new \RuntimeException('recording_source_authorisation_missing');
                        if ($this->sourceProbe($path, $relative)) throw new \RuntimeException('recording_source_identity_changed');
                        $this->finalizeDeletionLocked($row, $lockedJob, $asset, $confirmation, $tokenDigest, $recordingUid, $contentVersion, false, '', false, $permit);
                    });
                    $this->stats['deletions']++;
                    continue;
                }

                if ($phase === 'source_deleted') {
                    $this->archive->verify($objectKey, $sha, $bytes);
                    $deletion = $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $objectKey, $path): array {
                        $row = $this->repository->lockDeletionRow($deletionId);
                        if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                        $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                        $lockedJob = $this->repository->lockJob($recordingUid);
                        if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                        if ((string) ($row['operation_phase'] ?? '') !== 'source_deleted') throw new \RuntimeException('recording_deletion_scope_changed');
                        if (!$this->deletionFlag($row['delete_archive'] ?? false)) throw new \RuntimeException('recording_deletion_scope_changed');
                        if ((string) ($row['archive_object_key'] ?? '') !== '' && (string) $row['archive_object_key'] !== $objectKey) throw new \RuntimeException('recording_archive_identity_mismatch');
                        if (is_file($path) || is_link($path)) throw new \RuntimeException('recording_source_identity_changed');
                        $progress = $this->repository->deletionLeaseProgress($deletionId, $version, $tokenDigest, [
                            'operation_phase' => 'archive_prepared', 'archive_object_key' => $objectKey,
                            'operation_authorisation_id' => null,
                        ]);
                        if (!$progress) throw new \RuntimeException('recording_deletion_lease_lost');
                        return $progress;
                    });
                    $version = (int) $deletion['version'];
                    $phase = 'archive_prepared';
                    $currentRow = $deletion;
                }
                if ($phase !== 'archive_prepared') throw new \RuntimeException('recording_deletion_scope_changed');
                // Probe the confirmed archive node before requesting any new deletion permit.
                $this->assertArchiveIdentity($confirmation);
                $archiveExistsNow = $this->archive->exists($objectKey);
                if (!$archiveExistsNow) {
                    $originalPermit = (string) ($currentRow['operation_authorisation_id'] ?? '');
                    if (preg_match('/^[a-f0-9]{32}$/D', $originalPermit) !== 1) throw new \RuntimeException('recording_archive_authorisation_missing');
                    // Recovery of an already-completed archive unlink: emit one receipt using the
                    // original operation permit, without requesting permission for a new unlink.
                    $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $contentVersion, $asset, $confirmation, $objectKey, $path): void {
                        $row = $this->repository->lockDeletionRow($deletionId);
                        if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                        $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                        $lockedJob = $this->repository->lockJob($recordingUid);
                        if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                        if ((string) ($row['operation_phase'] ?? '') !== 'archive_prepared') throw new \RuntimeException('recording_deletion_scope_changed');
                        if (!$this->deletionFlag($row['delete_archive'] ?? false)) throw new \RuntimeException('recording_deletion_scope_changed');
                        if ((string) ($row['archive_object_key'] ?? '') !== '' && (string) $row['archive_object_key'] !== $objectKey) throw new \RuntimeException('recording_archive_identity_mismatch');
                        if (is_file($path) || is_link($path)) throw new \RuntimeException('recording_source_identity_changed');
                        $permit = (string) ($row['operation_authorisation_id'] ?? '');
                        if (preg_match('/^[a-f0-9]{32}$/D', $permit) !== 1) throw new \RuntimeException('recording_archive_authorisation_missing');
                        $this->assertArchiveIdentity($confirmation);
                        if ($this->archive->exists($objectKey)) throw new \RuntimeException('recording_deletion_scope_changed');
                        $this->finalizeDeletionLocked($row, $lockedJob, $asset, $confirmation, $tokenDigest, $recordingUid, $contentVersion, true, 'missing_recovery', false, $permit);
                    });
                    $this->stats['deletions']++;
                    continue;
                }
                // The object still exists: request a fresh destructive permit and enforce its
                // deadline and confirmed object identity at the actual archive unlink.
                $archiveJob = $this->repository->job($recordingUid) ?: $job;
                $archiveAuth = $this->beginDeletionAuthorisation($recordingUid, $contentVersion, $sha, true, $archiveJob, true);
                $holdVersion = (int) $archiveAuth['hold_version'];
                $holdState = (string) $archiveAuth['hold_state'];
                $archiveAuthExpires = (int) $archiveAuth['expires_at'];
                $archiveAuthId = (string) $archiveAuth['authorisation_id'];
                $deletion = $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $holdVersion, $holdState, $archiveAuthId, $objectKey): array {
                    $row = $this->repository->lockDeletionRow($deletionId);
                    if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                    $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                    $lockedJob = $this->repository->lockJob($recordingUid);
                    if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                    $this->assertDeletionHoldAndGeneration($lockedJob, $holdVersion, $holdState);
                    if ((string) ($row['operation_phase'] ?? '') !== 'archive_prepared') throw new \RuntimeException('recording_deletion_scope_changed');
                    if (!$this->deletionFlag($row['delete_archive'] ?? false)) throw new \RuntimeException('recording_deletion_scope_changed');
                    if ((string) ($row['archive_object_key'] ?? '') !== '' && (string) $row['archive_object_key'] !== $objectKey) throw new \RuntimeException('recording_archive_identity_mismatch');
                    $progress = $this->repository->deletionLeaseProgress($deletionId, $version, $tokenDigest, ['operation_authorisation_id' => $archiveAuthId]);
                    if (!$progress) throw new \RuntimeException('recording_deletion_lease_lost');
                    return $progress;
                });
                $version = (int) $deletion['version'];
                $receiptOnlyMode = true;
                $this->repository->db()->transaction(function (Database $db) use ($deletionId, $version, $tokenDigest, $recordingUid, $contentVersion, $holdVersion, $holdState, $archiveAuthExpires, $asset, $confirmation, $objectKey, $path): void {
                    $row = $this->repository->lockDeletionRow($deletionId);
                    if (!$row) throw new \RuntimeException('recording_deletion_lease_lost');
                    $this->requireDeletionLease($row, $version, $tokenDigest, $db->now());
                    $lockedJob = $this->repository->lockJob($recordingUid);
                    if (!$lockedJob) throw new \RuntimeException('recording_archive_confirmation_required');
                    $this->assertDeletionHoldAndGeneration($lockedJob, $holdVersion, $holdState);
                    if ((string) ($row['operation_phase'] ?? '') !== 'archive_prepared') throw new \RuntimeException('recording_deletion_scope_changed');
                    if (!$this->deletionFlag($row['delete_archive'] ?? false)) throw new \RuntimeException('recording_deletion_scope_changed');
                    if ((string) ($row['archive_object_key'] ?? '') !== '' && (string) $row['archive_object_key'] !== $objectKey) throw new \RuntimeException('recording_archive_identity_mismatch');
                    if (is_file($path) || is_link($path)) throw new \RuntimeException('recording_source_identity_changed');
                    if ($this->clock->now() > $archiveAuthExpires) throw new \RuntimeException('recording_deletion_authorisation_expired');
                    $this->assertArchiveIdentity($confirmation);
                    $archiveReceipt = '';
                    if ($this->archive->exists($objectKey)) {
                        if ($this->clock->now() > $archiveAuthExpires) throw new \RuntimeException('recording_deletion_authorisation_expired');
                        $deleted = $this->archive->delete($objectKey, $archiveAuthExpires, (string) $confirmation['destination_sha256'], (int) $asset['bytes'], (string) $confirmation['durable_commit_receipt']);
                        if (($deleted['deleted'] ?? false) !== true) throw new \RuntimeException('archive_deletion_failed');
                        $archiveReceipt = (string) ($deleted['receipt'] ?? '');
                    } else {
                        $archiveReceipt = 'missing_recovery';
                    }
                    $this->finalizeDeletionLocked($row, $lockedJob, $asset, $confirmation, $tokenDigest, $recordingUid, $contentVersion, true, $archiveReceipt, false, (string) ($row['operation_authorisation_id'] ?? ''));
                });
                $this->stats['deletions']++;
            } catch (\Throwable $error) {
                $message = $error->getMessage();
                if (str_contains($message, 'recording_deletion_lease_lost')) {
                    $this->stats['deletion_lease_lost']++;
                    continue;
                }
                if (str_contains($message, 'recording_deletion_scope_changed') || str_contains($message, 'recording_deletion_authorisation_expired') || str_contains($message, 'archive_deletion_deadline_expired')) {
                    if ($this->repository->deletionRequeue($deletionId, (int) $deletion['version'], $tokenDigest)) {
                        $this->stats['deletions_requeued'] = (int) ($this->stats['deletions_requeued'] ?? 0) + 1;
                    } else {
                        $this->stats['deletion_lease_lost']++;
                    }
                    continue;
                }
                if (str_contains($message, 'legal_hold_active') || str_contains($message, 'recording_deletion_hold_changed')) {
                    $outcome = $this->repository->deletionHoldOutcome($deletionId, (int) $deletion['version'], $tokenDigest);
                    if ($outcome === 'held') $this->stats['deletions_paused']++;
                    elseif ($outcome === 'pending') $this->stats['deletions_requeued'] = (int) ($this->stats['deletions_requeued'] ?? 0) + 1;
                    else $this->stats['deletion_lease_lost']++;
                    continue;
                }
                $attempts = (int) $deletion['attempts'];
                $state = $attempts >= (int) $deletion['max_attempts'] ? 'failed' : 'pending';
                $delay = min(3600, 15 * (2 ** max(0, $attempts - 1)));
                $outcome = $this->repository->deletionFailureOutcome($deletionId, (int) $deletion['version'], $tokenDigest, Support::safeReason($message), gmdate('Y-m-d H:i:s', $this->clock->now() + $delay), $state, $receiptOnlyMode);
                if ($outcome === 'lost') {
                    $this->stats['deletion_lease_lost']++;
                    continue;
                }
                if ($outcome === 'held') {
                    $this->stats['deletions_paused']++;
                    continue;
                }
                $this->stats['deletion_failures']++;
                $job = $this->repository->job($recordingUid);
                if ($job) { $failedKey = $this->eventKey('deletion_failed|' . $recordingUid . '|' . $contentVersion . '|' . $attempts); $this->outboxEnqueue('deletion_failed', $recordingUid, $contentVersion, $this->callbackPayload('deletion_failed', $job, ['idempotency_key' => $failedKey, 'failure_class' => Support::safeReason($message), 'attempt' => $attempts]), $failedKey); }
            }
        }
    }

    private function sourceProbe(string $path, string $relative): bool {
        $root = realpath($this->storage->readyRoot());
        if (!$root) throw new \RuntimeException('recording_source_probe_unavailable');
        $expected = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if ($path !== $this->storage->readyRoot() . '/' . $relative) throw new \RuntimeException('recording_source_path_invalid');
        $parent = dirname($expected);
        if (!is_dir($parent) || !is_readable($parent) || !is_executable($parent)) throw new \RuntimeException('recording_source_probe_unavailable');
        clearstatcache(true, $expected);
        $stat = @lstat($expected);
        if ($stat === false) return false;
        if (is_link($expected) || (($stat['mode'] & 0170000) !== 0100000)) throw new \RuntimeException('recording_source_identity_changed');
        return true;
    }

    private function deletionFlag(mixed $value): bool {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private function requireDeletionLease(array $row, int $version, string $tokenDigest, string $dbNow): void {
        if ((string) ($row['state'] ?? '') !== 'leased'
            || (int) ($row['version'] ?? 0) !== $version
            || (string) ($row['lease_token_digest'] ?? '') === ''
            || !hash_equals((string) $row['lease_token_digest'], $tokenDigest)
            || (string) ($row['lease_expires_at'] ?? '') <= $dbNow) {
            throw new \RuntimeException('recording_deletion_lease_lost');
        }
    }

    private function assertDeletionHoldAndGeneration(array $job, int $expectedVersion, string $expectedState): void {
        $actualState = (string) $job['legal_hold_state'];
        if ($actualState === 'active') throw new \RuntimeException('recording_legal_hold_active');
        if ((int) ($job['legal_hold_version'] ?? 0) !== $expectedVersion || $actualState !== $expectedState) {
            throw new \RuntimeException('recording_deletion_scope_changed');
        }
    }

    private function beginDeletionAuthorisation(string $recordingUid, int $contentVersion, string $destinationSha256, bool $deleteArchive, array $job, bool $confirm): array {
        $holdVersion = (int) ($job['legal_hold_version'] ?? 0);
        $holdState = (string) $job['legal_hold_state'];
        if ($holdState === 'active') throw new \RuntimeException('recording_legal_hold_active');
        $authorize = $this->wordpress->deletionAuthorisation($recordingUid, $contentVersion, $destinationSha256, $deleteArchive, $holdVersion, $holdState, 'authorize', '');
        $this->assertDeletionAuthorisation($authorize, $deleteArchive, $holdVersion, $holdState, 'authorize', '');
        $authorisationId = (string) ($authorize['authorisation_id'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/D', $authorisationId) !== 1) throw new \RuntimeException('recording_deletion_authorisation_mismatch');
        $expires = $this->assertDeletionAuthorisationExpiry($authorize);
        if (!$confirm) return ['hold_version' => $holdVersion, 'hold_state' => $holdState, 'authorisation_id' => $authorisationId, 'expires_at' => $expires];
        $confirmed = $this->wordpress->deletionAuthorisation($recordingUid, $contentVersion, $destinationSha256, $deleteArchive, $holdVersion, $holdState, 'confirm', $authorisationId);
        $this->assertDeletionAuthorisation($confirmed, $deleteArchive, $holdVersion, $holdState, 'confirm', $authorisationId);
        $expires = min($expires, $this->assertDeletionAuthorisationExpiry($confirmed));
        return ['hold_version' => $holdVersion, 'hold_state' => $holdState, 'authorisation_id' => $authorisationId, 'expires_at' => $expires];
    }

    private function assertDeletionAuthorisation(array $authorisation, bool $deleteArchive, int $holdVersion, string $holdState, string $operation, string $authorisationId): void {
        if (($authorisation['authorised'] ?? false) !== true) {
            $reason = Support::safeReason((string) ($authorisation['reason'] ?? 'refused'));
            if ($reason === 'legal_hold_active') throw new \RuntimeException('recording_legal_hold_active');
            if ($reason === 'legal_hold_state_mismatch') throw new \RuntimeException('recording_deletion_hold_changed');
            throw new \RuntimeException('recording_deletion_not_authorised:' . $reason);
        }
        if ((int) ($authorisation['protocol_version'] ?? 0) !== 2
            || $this->deletionFlag($authorisation['delete_archive'] ?? null) !== $deleteArchive
            || (int) ($authorisation['legal_hold_generation'] ?? -1) !== $holdVersion
            || (string) ($authorisation['legal_hold_state'] ?? '') !== $holdState
            || (string) ($authorisation['operation'] ?? '') !== $operation
            || preg_match('/^[a-f0-9]{32}$/D', (string) ($authorisation['authorisation_id'] ?? '')) !== 1
            || ($operation === 'confirm' && (string) $authorisation['authorisation_id'] !== $authorisationId)) {
            throw new \RuntimeException('recording_deletion_authorisation_mismatch');
        }
    }

    private function assertDeletionAuthorisationExpiry(array $authorisation): int {
        $now = $this->clock->now();
        $expires = (int) ($authorisation['operation_expires_at'] ?? 0);
        if ($expires < 1) $expires = (int) ($authorisation['permit_expires_at'] ?? 0);
        $envelopeExpires = (int) ($authorisation['_envelope_expires_at'] ?? 0);
        if ($expires < 1 || $envelopeExpires < 1 || $now > $expires || $now > $envelopeExpires) {
            throw new \RuntimeException('recording_deletion_authorisation_expired');
        }
        return min($expires, $envelopeExpires);
    }

    private function assertArchiveIdentity(array $confirmation): void {
        $configured = (string) ($confirmation['archive_node_identity'] ?? '');
        $identity = $this->archive->identity();
        if (($identity['mounted'] ?? false) !== true) throw new \RuntimeException('archive_mount_absent');
        if ($configured === '' || !hash_equals($configured, (string) ($identity['identity'] ?? ''))) {
            throw new \RuntimeException('archive_identity_mismatch');
        }
    }

    private function rowHash(array $row, array $asset): string {
        $prepared = (string) ($row['source_sha256'] ?? '');
        if ($prepared !== '' && !hash_equals($prepared, (string) $asset['sha256'])) throw new \RuntimeException('recording_source_identity_changed');
        return (string) $asset['sha256'];
    }

    private function unlinkPreparedSource(string $path, string $relative, array $row, string $sha256, array $asset, int $deadline = 0): void {
        $root = realpath($this->storage->readyRoot());
        $real = realpath($path);
        if (!$root || !$real || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || is_link($path)) throw new \RuntimeException('recording_source_path_invalid');
        $before = @lstat($path);
        if (!is_array($before)) throw new \RuntimeException('recording_source_missing');
        if ((string) $before['dev'] !== (string) ($row['source_device'] ?? '')
            || (string) $before['ino'] !== (string) ($row['source_inode'] ?? '')
            || (int) $before['size'] !== (int) ($row['source_size'] ?? -1)) {
            throw new \RuntimeException('recording_source_identity_changed');
        }
        if ((int) $before['size'] !== (int) $asset['bytes'] || !hash_equals($sha256, (string) hash_file('sha256', $path))) {
            throw new \RuntimeException('recording_source_identity_changed');
        }
        $dir = dirname($path); $base = basename($path);
        $handle = opendir($dir);
        if (!is_resource($handle)) throw new \RuntimeException('recording_source_directory_unavailable');
        $cwd = getcwd();
        try {
            if (!chdir($dir) || realpath((string) getcwd()) !== $root . '/' . dirname($relative)) throw new \RuntimeException('recording_source_directory_invalid');
            $after = lstat($base);
            if (!is_array($after) || $after['dev'] !== $before['dev'] || $after['ino'] !== $before['ino'] || $after['size'] !== $before['size']) throw new \RuntimeException('recording_source_identity_changed');
            if ($deadline < 1 || $this->clock->now() > $deadline) throw new \RuntimeException('recording_deletion_authorisation_expired');
            if (!@unlink($base)) throw new \RuntimeException('recording_source_deletion_failed');
        } finally {
            if ($cwd !== false) @chdir($cwd);
            closedir($handle);
        }
        $this->storage->fsyncDirectory($dir);
    }

    private function finalizeDeletionLocked(array $row, array $job, array $asset, array $confirmation, string $tokenDigest, string $recordingUid, int $contentVersion, bool $archiveDeleted, string $archiveReceipt, bool $legacyMissingSource, string $authorisationId): void {
        $parts = [];
        $sourceMissing = $legacyMissingSource || $this->deletionFlag($row['operation_source_missing'] ?? false);
        if ($sourceMissing) $parts[] = 'source_missing=1';
        else {
            $parts[] = 'dev=' . (string) $row['source_device'];
            $parts[] = 'ino=' . (string) $row['source_inode'];
        }
        $parts[] = 'size=' . (int) $asset['bytes'];
        $parts[] = 'sha256=' . (string) $asset['sha256'];
        $parts[] = 'archive_deleted=' . ($archiveDeleted ? '1' : '0');
        if ($archiveReceipt !== '') $parts[] = 'archive_receipt=' . str_replace(';', ',', $archiveReceipt);
        $parts[] = 'deleted_at=' . $this->dbNow();
        $receipt = implode(';', $parts);
        if (!$this->repository->jobUpdate($recordingUid, (int) $job['version'], ['state' => 'archived_vps_deleted'])) throw new \RuntimeException('recording_job_version_conflict');
        $this->repository->assetUpsert([
            'recording_uid' => $recordingUid, 'content_version' => $contentVersion, 'path_relative' => (string) $asset['path_relative'],
            'state' => 'deleted', 'bytes' => (int) $asset['bytes'], 'sha256' => (string) $asset['sha256'],
            'duration_ms' => $asset['duration_ms'], 'width' => $asset['width'], 'height' => $asset['height'],
            'video_codec' => $asset['video_codec'], 'audio_codec' => $asset['audio_codec'],
            'video_streams' => $asset['video_streams'], 'audio_streams' => $asset['audio_streams'],
            'sync_offset_ms' => $asset['sync_offset_ms'], 'verified_at' => $asset['verified_at'],
        ]);
        $fields = [
            'state' => 'completed', 'deletion_receipt' => $receipt, 'operation_phase' => 'completed',
            'resume_requested' => false, 'source_size' => (int) $asset['bytes'], 'source_sha256' => (string) $asset['sha256'],
            'archive_object_key' => (string) $confirmation['destination_object_key'],
            'operation_authorisation_id' => $authorisationId,
        ];
        if (!$sourceMissing) {
            $fields['source_device'] = (string) $row['source_device'];
            $fields['source_inode'] = (string) $row['source_inode'];
        }
        if (!$this->repository->deletionLeaseUpdate((int) $row['id'], (int) $row['version'], $tokenDigest, $fields)) {
            throw new \RuntimeException('recording_deletion_lease_lost');
        }
        $sourceDeletedKey = $this->eventKey('source_deleted|' . $recordingUid . '|' . $contentVersion . '|' . ($archiveDeleted ? 'archive' : 'source'));
        $this->outboxEnqueue('source_deleted', $recordingUid, $contentVersion, $this->callbackPayload('source_deleted', $job, [
            'idempotency_key' => $sourceDeletedKey, 'deleted_source_bytes' => (int) $asset['bytes'],
            'deleted_source_sha256' => (string) $asset['sha256'], 'deletion_receipt' => $receipt,
            'archive_deleted' => $archiveDeleted, 'authorisation_id' => $authorisationId,
        ]), $sourceDeletedKey);
    }

    private function handleTransferCommand(array $payload): void {
        $job = $this->repository->job((string) ($payload['recording_uid'] ?? ''));
        if (!$job) throw new \RuntimeException('recording_job_not_found');
        $asset = $this->repository->asset((string) $job['recording_uid'], (int) $job['content_version']);
        if (!$asset || (string) $asset['state'] !== 'verified') throw new \RuntimeException('recording_source_not_verified');
        $objectKey = $this->archive->objectKey((string) $job['lesson_uid'], (string) $job['recording_uid'], (int) $job['content_version'], (string) $asset['sha256']);
        $tempKey = $objectKey . '.part-' . substr(Support::digest((string) $job['recording_uid'] . '|' . (int) $job['content_version']), 0, 12);
        $this->repository->transferCreate((string) $job['recording_uid'], (int) $job['content_version'], $objectKey, $tempKey);
    }

    private function handleArchiveVerification(array $payload): void {
        $job = $this->repository->job((string) ($payload['recording_uid'] ?? ''));
        if (!$job) return;
        $asset = $this->repository->asset((string) $job['recording_uid'], (int) $job['content_version']);
        $confirmation = $this->repository->confirmationFor((string) $job['recording_uid'], (int) $job['content_version']);
        if (!$asset || !$confirmation) throw new \RuntimeException('recording_archive_confirmation_required');
        $this->archive->verify((string) $confirmation['destination_object_key'], (string) $confirmation['destination_sha256'], (int) $confirmation['destination_bytes']);
    }

    private function handleDeletionCommand(array $payload): void {
        $job = $this->repository->job((string) ($payload['recording_uid'] ?? ''));
        if (!$job) return;
        $updated = $this->applyLegalHoldPayload($job, $payload);
        if ($updated === null) return;
        $job = $updated;
        $resume = isset($payload['legal_hold_state']) && (string) $payload['legal_hold_state'] !== 'active';
        $this->repository->deletionCreate((string) $job['recording_uid'], (int) $job['content_version'], (bool) ($payload['delete_archive'] ?? false), $resume);
    }

    private function handleWithdrawal(array $payload): void {
        $job = $this->repository->job((string) ($payload['recording_uid'] ?? ''));
        if (!$job) return;
        $requestedArchiveDelete = (bool) ($payload['delete_archive'] ?? false);
        $existingDeletion = $this->repository->deletion((string) $job['recording_uid'], (int) $job['content_version']);
        if ((string) $job['state'] === 'archived_vps_deleted' && $existingDeletion
            && (string) $existingDeletion['state'] === 'completed'
            && (!$requestedArchiveDelete || $this->deletionFlag($existingDeletion['delete_archive'] ?? false))) {
            return;
        }
        if ((string) $job['provider_egress_id'] !== '' && in_array((string) $job['state'], ['recording_requested', 'recording_active'], true)) {
            $this->egress->stop((string) $job['provider_egress_id']);
        }
        if ((string) $job['state'] !== 'deletion_required') {
            if (!$this->repository->jobUpdate((string) $job['recording_uid'], (int) $job['version'], ['state' => 'deletion_required'])) {
                throw new \RuntimeException('recording_job_version_conflict');
            }
            $job = $this->repository->job((string) $job['recording_uid']) ?: $job;
        }
        $this->repository->deletionCreate((string) $job['recording_uid'], (int) $job['content_version'], $requestedArchiveDelete, false);
    }

    private function sendOutbox(): void {
        if (!$this->wordpress->configured()) return;
        foreach ($this->repository->outboxClaim(50) as $row) {
            $tokenDigest = Support::digest((string) $row['_lease_token']);
            try {
                $payload = json_decode((string) $row['payload_json'], true);
                if (!is_array($payload)) throw new \RuntimeException('outbox_payload_invalid');
                $this->wordpress->callback($payload);
                $this->repository->outboxSent((int) $row['id'], $tokenDigest);
                $this->stats['outbox_sent']++;
            } catch (\Throwable $error) {
                $this->repository->outboxRetry((int) $row['id'], $tokenDigest, $error->getMessage());
                $this->stats['outbox_failed']++;
            }
        }
    }

    private function sendHealth(): void {
        if (!$this->wordpress->configured()) return;
        if ($this->lastHealthSent !== null && $this->clock->now() - $this->lastHealthSent < 60) return;
        try {
            $this->wordpress->health($this->health());
            $this->lastHealthSent = $this->clock->now();
        } catch (\Throwable $error) {
            $this->stats['health_failed'] = Support::safeReason($error->getMessage());
        }
    }

    public function health(): array {
        $storage = $this->storage->describe();
        $archive = $this->archive->identity();
        $tailscale = $this->tailscaleConnected();
        $transportConnected = $this->secureTransportConnected($tailscale);
        $ready = $storage['accepting'] && $archive['mounted'] && $transportConnected;
        return [
            'event' => 'health', 'ready' => $ready, 'service_id' => (string) $this->config->get('service_id'),
            'storage_free_bytes' => $storage['free_bytes'], 'storage_free_percent' => $storage['free_percent'],
            'archive_mount_identity' => $archive['identity'], 'archive_available' => $archive['mounted'],
            'archive_free_bytes' => $archive['free_bytes'], 'tailscale_connected' => $tailscale,
            'secure_transport' => (string) $this->config->get('secure_transport'), 'secure_transport_connected' => $transportConnected,
            'host_load_per_cpu' => $this->metrics->snapshot()['load_per_cpu'],
            'host_memory_available_bytes' => $this->metrics->snapshot()['memory_available_bytes'],
            'egress_cpu_percent' => (float) $this->config->get('egress_cpu_percent'),
            'egress_memory_bytes' => (int) $this->config->get('egress_memory_bytes'),
            'oldest_queue_age_seconds' => $this->repository->oldestQueueAge(),
            'emergency_stop_active' => $this->emergencyStopActive(),
            'queue_states' => $this->repository->queueStates(),
            'recorder_version' => 'recorder-archiver-1.0.0', 'queue_counts' => $this->repository->counts(),
            'received_at' => $this->clock->now(),
        ];
    }

    /** Local hard stop used by operators even when WordPress is unreachable. */
    public function emergencyStopActive(): bool {
        $file = (string) $this->config->get('emergency_stop_file');
        return $file !== '' && is_file($file);
    }

    /** Verify the active transport, not just a configured override. */
    private function secureTransportConnected(bool $tailscale): bool {
        $transport = (string) $this->config->get('secure_transport');
        if ($transport === 'ssh-reverse-tunnel') {
            $host = (string) $this->config->get('archive_ssh_host');
            $port = (int) $this->config->get('archive_ssh_port', 22);
            if ($host === '' || $port < 1) return false;
            $socket = @fsockopen($host, $port, $errno, $errstr, 2);
            if (is_resource($socket)) { fclose($socket); return true; }
            return false;
        }
        $override = $this->config->get('secure_transport_connected_override');
        if ($override !== null && $override !== '') return in_array(strtolower((string) $override), ['1','true','yes'], true);
        return $tailscale;
    }

    private function tailscaleConnected(): bool {
        $override = getenv('DZN_TAILSCALE_CONNECTED');
        if ($override !== false) return $override === '1' || strtolower($override) === 'true';
        $binary = (string) $this->config->get('tailscale_binary');
        if (!is_executable($binary)) return false;
        $command = escapeshellarg($binary) . ' status --json 2>/dev/null';
        $output = shell_exec($command);
        if (!is_string($output) || $output === '') return false;
        $decoded = json_decode($output, true);
        return is_array($decoded) && (string) ($decoded['BackendState'] ?? '') === 'Running';
    }

    private function callbackPayload(string $event, array $job, array $extra = []): array {
        return array_merge([
            'event' => $event, 'recording_uid' => (string) $job['recording_uid'],
            'content_version' => (int) $job['content_version'], 'source' => 'recorder',
            'actor_id' => 0, 'occurred_at' => $this->now(),
            'idempotency_key' => $this->eventKey($event . '|' . $job['recording_uid'] . '|' . (int) $job['content_version']),
        ], $extra);
    }

    private function outboxEnqueue(string $event, string $recordingUid, int $contentVersion, array $payload, string $key): void {
        try { $this->repository->outboxEnqueue($event, $recordingUid, $contentVersion, $payload, $key); }
        catch (\Throwable $error) { if (!str_contains($error->getMessage(), 'digest_conflict')) throw $error; }
    }

    private function eventKey(string $value): string { return Support::digest('dzn-recorder-event|' . $value); }
    private function now(): string { return gmdate('Y-m-d H:i:s', $this->clock->now()); }
    private function dbNow(): string { return $this->repository->db()->now(); }
}
