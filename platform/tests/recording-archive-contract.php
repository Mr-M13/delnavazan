<?php
/**
 * Static source contract for the recording/Pi boundary.
 *
 * It proves the declared safeguards are present in the source. It does not prove a real provider,
 * VPS, Pi or production end-to-end run.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$fail = [];
$need = static function (bool $ok, string $message) use (&$fail): void { if (!$ok) $fail[] = $message; };

$migrator = $read('src/Core/Infrastructure/Migration/Migrator.php');
$plugin = $read('delnavazan-platform.php');
$control = $read('src/Core/Application/Recording/RecordingControlPlane.php');
$lifecycle = $read('src/Core/Application/Recording/RecordingLifecycle.php');
$grant = $read('src/Core/Application/Recording/RecordingPlaybackGrantService.php');
$playbackPolicy = $read('src/Core/Application/Recording/RecordingPlaybackPolicy.php');
$flags = $read('src/Core/Application/Recording/RecordingFeatureFlags.php');
$issuer = $read('src/Integrations/LiveKit/LiveKitJwtIssuer.php');
$authorizer = $read('src/Integrations/LiveKit/LiveKitClassroomAuthorizer.php');
$decision = $read('src/Core/Application/RecordingDecisionAuthorityService.php');
$withdrawal = $read('src/Core/Application/ConsentWithdrawalService.php');
$admin = $read('src/Admin/Controller/RecordingOperationsController.php');

foreach (['067_recording_archive_authority','install_recording_archive_authority','verify_recording_archive_authority_schema','}recordings','}recording_events','}recording_commands','}recording_archive_confirmations','}recording_playback_access','dzn_manage_recording_operations','dzn_retry_recording_commands','dzn_reconcile_recordings','dzn_manage_recording_legal_hold'] as $x) $need(str_contains($migrator, $x), 'missing migration/capability authority ' . $x);
$need(str_contains($migrator, '067_recording_archive_authority'), 'migration ledger must include 067');
$need(!preg_match('/INSERT\s+INTO[^;]*recordings/i', $migrator), 'migration must not backfill a recording or decision');

// The retired LiveKit recording-operations Settings task and emergency-stop UI are gone.
$need(!str_contains($read('src/Admin/Controller/Menu.php'), 'dzn-recordings'), 'retired recording Settings route still registered');
$need(!str_contains($read('src/Admin/Controller/AdminShellController.php'), "'recordings' => ['Recordings'"), 'retired recording Settings tab still visible');
foreach (['RecordingInvalidationListener','RecordingWithdrawalListener','RecordingReconciliationWorker','RecordingServiceRestController'] as $x) $need(str_contains($plugin, $x), 'bootstrap missing ' . $x);
$need(!str_contains($plugin, 'RecordingOperationsController::register()'), 'retired recording operations admin route still registered');

foreach (['assertCaptureAuthorised','RecordingFeatureFlags::captureEnabledForLesson','freshServiceHealth','dzn_recording_withdrawal_requested','recording_idempotency_conflict','recording_legal_hold_active','recording_archive_confirmation_required','deletionAuthorisation','recording_archive_confirmation_signature_invalid'] as $x) $need(str_contains($control . $withdrawal . $flags, $x), 'control-plane safeguard missing ' . $x);
foreach (['$_POST','$_REQUEST','$_GET','wp_upload_dir','wp_handle_upload','move_uploaded_file'] as $x) $need(!str_contains($control, $x), 'control plane must not use browser/upload input ' . $x);
foreach (['livekit_api_secret','livekit_secret','StartRoomCompositeEgress','livekit.Egress','file_outputs'] as $x) $need(!str_contains($control . $grant, $x), 'WordPress control plane must not hold Egress authority ' . $x);

$need(str_contains($issuer, "'roomRecord' => false"), 'participant tokens must retain roomRecord=false');
$need(str_contains($authorizer, 'livekit_recording_not_authorised'), 'LiveKit authorizer must fail closed on recording');
$need(str_contains($authorizer, 'RecordingAuthorisationGate'), 'authorizer must use the canonical gate');
$need(!str_contains($authorizer, 'Egress'), 'participant authorizer must not own Egress');

$need(str_contains($decision, 'CAPTURE_ENABLED=false'), 'build capture flag must remain disabled');
$need(str_contains($decision, 'RESEARCH_EXPORT_ENABLED=false'), 'build research-export flag must remain disabled');
$need(str_contains($flags, 'in_array($environment,array(\'local\',\'development\',\'staging\'),true)'), 'staging capture override must be environment bound');
$need(str_contains($flags, "PRODUCTION_APPROVAL_CONSTANT"), 'production activation must require an explicit owner approval constant');
$need(str_contains($flags, "\$environment==='production'"), 'production activation must be production-environment bound');
$need(str_contains($flags, 'STAGING_COHORT_OPTION'), 'capture must require an explicit cohort');
$need(str_contains($flags, 'emergencyStop'), 'capture must honour the emergency stop');
$need(!str_contains($flags, 'RESEARCH_EXPORT_ENABLED=true'), 'research export must not be enabled by recording code');

foreach (['recording_requested','recording_active','recording_finalising','recording_verified','awaiting_archive','transferring','transfer_retry_pending','archive_verification','archived','vps_deletion_pending','archived_vps_deleted','failed','quarantined','deletion_required'] as $state) $need(str_contains($lifecycle, $state), 'missing canonical state ' . $state);
$need(str_contains($lifecycle, 'public const STATES'), 'missing canonical state registry');

$need(str_contains($grant, 'TTL_SECONDS=120'), 'playback grants must be bounded to two minutes');
$need(str_contains($grant, 'playbackConsent(') && str_contains($grant, 'consent_current') && str_contains($grant, 'guardian_scope_valid'), 'playback grant must check live consent and explicit guardian authority scope');
$need(str_contains($read('../services/playback-gateway/src/SessionStore.php'), 'min($expiresAt, $grantExpires)') && str_contains($read('../services/playback-gateway/src/GrantValidator.php'), 'const MAX_TTL = 120'), 'gateway tickets and grants must be bounded and capped at grant expiry');
foreach (['recording_uid','content_version','principal_type','principal_id','jti','nbf','exp','archive_object_key'] as $x) $need(str_contains($grant, $x), 'playback grant missing binding ' . $x);
$need(str_contains($grant, 'recordPlaybackEvent') && str_contains($grant, 'refuse'), 'playback must append allow/refuse audit');
$need(str_contains($grant, "resolve('guardian', \$studentId)") && str_contains($grant, "&&\$id===(int)\$row->student_id"), 'playback must resolve guardian explicitly with student binding');
$need(str_contains($grant, 'if(!$owned)return self::emptyDescriptor();'), 'non-owner descriptors must suppress recording metadata');
$need(str_contains($playbackPolicy, 'withdrawal_blocking') && str_contains($playbackPolicy, 'archive_available'), 'playback policy must check withdrawal and archive availability');

$need(str_contains($read('src/Core/Application/Recording/RecordingMediaEvidencePolicy.php'), 'source_sha256') || str_contains($read('src/Core/Application/Recording/RecordingMediaEvidencePolicy.php'), 'sha256'), 'media evidence must bind SHA-256');
$need(str_contains($read('src/Core/Application/Recording/RecordingMediaEvidencePolicy.php'), 'file_closed'), 'media evidence must require a closed file');

$serviceRoot = dirname($root) . '/services';
$need(is_file($serviceRoot . '/recorder-archiver/src/Storage/StorageLayout.php'), 'recorder storage layout missing');
$need(is_file($serviceRoot . '/recorder-archiver/src/Archive/RsyncArchiveAdapter.php'), 'resumable rsync adapter missing');
$need(is_file($serviceRoot . '/recorder-archiver/src/Provider/LiveKitEgressClient.php'), 'Egress adapter missing');
$need(is_file($serviceRoot . '/recorder-archiver/src/Worker.php'), 'recorder worker missing');
$need(is_file($serviceRoot . '/playback-gateway/src/RangeStreamer.php'), 'playback range streamer missing');
$need(is_file($serviceRoot . '/playback-gateway/src/ConcurrencyLimiter.php'), 'playback concurrency limiter missing');
$need(is_file($serviceRoot . '/infra/tailscale-acl.example.hujson'), 'Tailscale ACL example missing');
$need(is_file($serviceRoot . '/infra/mbox-provision.sh'), 'Pi provisioning script missing');
$need(is_file($root . '/docs/RECORDING-PI-ARCHIVAL.md'), 'recording implementation/runbook documentation missing');

$storage = $read('../services/recorder-archiver/src/Storage/StorageLayout.php');
foreach (['0700','0600','same_filesystem','fsync','atomic','promote'] as $x) $need(str_contains($storage, $x), 'storage safety missing ' . $x);
$worker = $read('../services/recorder-archiver/src/Worker.php');
foreach (['archive_mount_absent','recording_source_path_invalid','recording_archive_confirmation_required','recording_legal_hold_active','recording_source_identity_changed','delete_archive'] as $x) $need(str_contains($worker, $x), 'deletion safety missing ' . $x);
$need(!preg_match('/unlink\s*\(\s*\$(payload|command|request)/', $worker), 'deletion must not unlink a request-supplied path');
$need(str_contains($read('../services/recorder-archiver/src/Archive/RsyncArchiveAdapter.php'), 'BatchMode=yes'), 'archive SSH must be non-interactive');
$need(str_contains($read('../services/recorder-archiver/src/Archive/RsyncArchiveAdapter.php'), 'StrictHostKeyChecking=yes'), 'archive SSH must verify host keys');
$need(str_contains($worker, 'recording_emergency_stop_active'), 'recorder must honour the local emergency stop');
$need(str_contains($worker, 'queue_states'), 'recorder health must expose queue depth');
$need(str_contains($read('../services/recorder-archiver/bin/router.php'), "/metrics"), 'recorder must expose Prometheus metrics');
$need(str_contains($read('../services/playback-gateway/src/App.php'), "/metrics"), 'playback gateway must expose Prometheus metrics');
$need(str_contains($read('src/Core/Application/Recording/RecordingFeatureFlags.php'), 'EMERGENCY_STOP_OPTION'), 'WordPress must expose the durable emergency stop');
$need(str_contains($read('src/Core/Application/Recording/RecordingControlPlane.php'), 'engageEmergencyStop'), 'control plane must engage the emergency stop');
$need(!str_contains($read('src/Admin/Controller/RecordingOperationsController.php'), "operation==='emergency_stop'"), 'retired emergency-stop UI handler remains in the admin controller');
$need(str_contains($read('src/Core/Application/Recording/RecordingControlPlane.php'), 'engageEmergencyStop'), 'the durable safety control must remain available to archive/legal-hold operations');
$need(str_contains($read('src/Core/Application/Recording/RecordingFeatureFlags.php'), 'GLOBAL_CAPTURE_OPTION'), 'historical capture state must remain readable');
$need(str_contains($read('src/Core/Application/Recording/RecordingControlPlane.php'), 'setGlobalCapture'), 'historical control plane must remain intact');
$need(!str_contains($read('src/Admin/Controller/GeneralSettingsController.php'), 'ACTION_RECORDING_CAPTURE'), 'General must no longer expose a recording-capture switch');
$need(str_contains($read('src/Integrations/LiveKit/LiveKitWebhookController.php'), 'maybeStartRecording'), 'LiveKit admission must request recording for canonical lessons');
$need(str_contains($read('src/Integrations/LiveKit/LiveKitWebhookController.php'), 'requestStopForLesson'), 'LiveKit room finish must stop the lesson recording');
$need(str_contains($read('../theme/assets/js/music-classroom.js'), "now - lastTap < 300"), 'classroom must distinguish single tap from double tap');
$need(str_contains($read('../theme/assets/js/music-classroom.js'), 'webkitEnterFullscreen'), 'classroom must use native video fullscreen on iOS');
$need(str_contains($read('../theme/assets/js/music-classroom.js'), 'red: true'), 'classroom must enable Opus redundancy');

$gateway = $read('../services/playback-gateway/src/RangeStreamer.php');
foreach (['Accept-Ranges: bytes','Content-Range','206','416'] as $x) $need(str_contains($gateway, $x), 'gateway range support missing ' . $x);
$need(str_contains($gateway, "'HEAD'"), 'gateway must support HEAD');
$need(str_contains($read('../services/playback-gateway/src/ArchiveResolver.php'), 'archive_mount_absent'), 'gateway must fail closed without the Pi mount');
$need(str_contains($read('../services/playback-gateway/src/AccessLog.php'), 'unset($entry'), 'gateway log must strip raw grant/token fields');
$need(!str_contains($read('../services/playback-gateway/src/App.php'), 'wp_upload_dir'), 'gateway must not use WordPress uploads');

$need(str_contains($read('src/Core/Application/MlDatasetEligibilityService.php'), 'recording_authorised'), 'ML eligibility must remain separate');
$need(!str_contains($control . $grant . $admin, 'consent_dataset_items'), 'recording/playback must not touch ML dataset storage');
$need(str_contains($control, 'function withdrawForLessonWithinTransaction') && str_contains($read('src/Core/Application/ConsentLifecycleWorker.php'), 'withdrawForLessonWithinTransaction'), 'consent withdrawal jobs must execute recording disposition in the worker lease transaction');
$need(str_contains($control, '$occurredAt=$this->datetime($occurredAt);') && str_contains($control, 'private function datetime(int|string $value):string'), 'Recording event/non-event DATETIME writes must normalize Unix seconds and reject non-timestamp strings');
$need(str_contains($control, "'state'=>(string)\$command->state,'version'=>(int)\$command->version"), 'Recording command retry must be fenced by current state and version');
$need(str_contains($control, "START TRANSACTION") && str_contains($control, "recording_legal_hold_failed"), 'Legal-hold update, event, deletion-command cancellation and reconcile enqueue must share one transaction boundary');
$need(str_contains($control, 'recording_persistence_failed:rollback_failed') && str_contains($control, 'private function rollbackAfter(\Throwable $error):void'), 'Transaction rollback failures must surface while preserving the original exception');
$need(str_contains($control, 'private function transactional(callable $work):mixed') && str_contains($control, 'private function archiveConfirmationCount(int $recordingId,int $contentVersion):int') && str_contains($control, "confirmation_time'=>\$storedConfirmationTime"), 'Archive confirmation, legal hold and command completion must use checked transactions with validated timestamps and read-error handling');
$need(str_contains($control, "if(\$count===null||\$count===false)throw new \RuntimeException('recording_persistence_failed')"), 'Archive confirmation reads must fail closed on database read errors');
$need(str_contains($control, "'legal-hold-reconcile|'.") && str_contains($control, "'source-deletion-release|'.") && str_contains($control, "SELECT * FROM {\$p}recording_events WHERE idempotency_key=%s"), 'Legal-hold transitions and archive replay must use distinct version-bound identities and replay digests');
$need(str_contains($control, "if(\$state==='cancelled')") && str_contains($control, "in_array(\$state,array('pending','leased','failed','expired','dead'),true)"), 'Command completion must acknowledge durable execution by command identity and ignore cancelled work');
$need(str_contains($control, "recording_command_payload_invalid") && str_contains($control, "(int)\$command->content_version!==\$contentVersion"), 'Command completion must reject missing keys and bind the command content version');
$need(str_contains($control, "recording_transition_deferred:out_of_order") && str_contains($control, 'archiveReceiptMatches') && str_contains($control, 'legacyMatch'), 'Archive confirmation must defer non-applicable transitions and verify legacy receipts');
$need(str_contains($worker, 'applyLegalHoldPayload') && str_contains($worker, 'parkHeldDeletions') && str_contains($worker, 'legal_hold_version'), 'Recorder hold transitions must be fenced by recording version and held deletion work must park without consuming retries');
$recorderDatabase = $read('../services/recorder-archiver/src/Database.php');
$need(str_contains($recorderDatabase, 'BEGIN IMMEDIATE') && str_contains($recorderDatabase, 'pg_advisory_xact_lock') && str_contains($recorderDatabase, 'ADD COLUMN IF NOT EXISTS legal_hold_version BIGINT'), 'Recorder schema migration must serialize existing-database column addition on SQLite and PostgreSQL');
$recorderRepository = $read('../services/recorder-archiver/src/Repository.php');
$need(str_contains($recorderRepository, 'parkHeldDeletions') && str_contains($recorderRepository, 'deletionLeaseUpdate') && str_contains($recorderRepository, "state='held'"), 'Recorder deletion queue must park held work and guard completion by lease version and token');
$need(str_contains($worker, "source_deleted|' . \$recordingUid . '|' . \$contentVersion . '|'") && str_contains($worker, "(bool) (\$payload['delete_archive'] ?? false)"), 'Recorder withdrawal must honour delete_archive and use distinct source/archive deletion receipt identities');
$need(str_contains($worker, "'completion_basis' => 'command_identity'") && str_contains($worker, 'recording_job_version_conflict'), 'Recorder acknowledgement and legal-hold reconciliation must state and enforce the command-identity completion protocol');
$need(str_contains($control, 'resolveLegalHoldGeneration') && str_contains($control, 'legal_hold_generation') && str_contains($control, "'delete_archive'=>\$deleteArchive") && str_contains($control, "disposition_state!=='deletion_required'"), 'Deletion authorisation must bind deletion scope and the current legal-hold generation');
$need(str_contains($control, 'source_cleanup_pending_archive') && str_contains($control, "\$extra=\$archiveDeleted?array('authoritative_location'=>'none'):array()"), 'Source and archive deletion receipts must be separate monotonic facts that never restore mbox after archive deletion');
$need(str_contains($control, "\$locked=\$this->lockRecording((int)\$recording->id);") && str_contains($control, "'source_bytes_mismatch'") && str_contains($control, "'source_digest_mismatch'"), 'Archive confirmation must validate source identity against the locked recording row');
$need(str_contains($worker, 'operation_phase') && str_contains($worker, 'source_prepared') && str_contains($worker, 'archive_prepared') && str_contains($worker, 'finalizeDeletionLocked') && str_contains($worker, 'requireDeletionLease') && str_contains($worker, "'missing_recovery'"), 'Recorder deletion must persist a durable operation record, fence destructive operations by the live lease, and finalize bookkeeping atomically');
$need(str_contains($recorderRepository, 'resume_requested') && str_contains($recorderRepository, 'deletionLeaseProgress') && str_contains($recorderRepository, 'deletionHoldOutcome') && str_contains($recorderRepository, 'deletionRequeue'), 'Recorder deletion intent and release handling must survive live leases and in-flight refusals');
$need(str_contains($read('../services/recorder-archiver/src/Archive/ArchivePort.php'), 'function exists') && str_contains($read('../services/recorder-archiver/src/Archive/LocalArchiveAdapter.php'), 'function exists') && str_contains($read('../services/recorder-archiver/src/Archive/RsyncArchiveAdapter.php'), 'function exists'), 'Archive adapters must expose non-destructive existence checks for crash recovery');
$pgLockPosition = strpos($recorderDatabase, "SELECT pg_advisory_xact_lock(hashtext('dzn_recorder_schema'))");
$pgSchemaPosition = strpos($recorderDatabase, 'foreach ($this->schema() as $statement) $this->pdo->exec($statement);', $pgLockPosition === false ? 0 : $pgLockPosition);
$need($pgLockPosition !== false && $pgSchemaPosition !== false && $pgLockPosition < $pgSchemaPosition && str_contains($recorderDatabase, 'ALTER TABLE deletion_jobs ADD COLUMN IF NOT EXISTS'), 'PostgreSQL schema bootstrap and additive migration columns must serialize under the same advisory-lock transaction');
$need(str_contains($recorderDatabase, 'clock_timestamp()') && !str_contains($recorderDatabase, "to_char(now() AT TIME ZONE 'UTC'"), 'PostgreSQL destructive lease checks must use a fresh clock_timestamp() inside transactions');
$need(str_contains($control, 'deletion_permit_issued') && str_contains($control, 'deletion_started') && str_contains($control, 'deletion_in_progress') && str_contains($control, 'legal_hold_generation_reconciled') && str_contains($control, 'withdrawal_already_deleted') && str_contains($control, 'archive_deletion_scope_mismatch'), 'Deletion authorization must use two-phase permits, explicit in-flight hold outcomes, legacy hold generation reconciliation, terminal withdrawals and archive receipt scope enforcement');
$need(str_contains($control, 'unproven_deletion') && str_contains($control, "event_type='deletion_started'") && str_contains($control, 'recording_legal_hold_active'), 'WordPress receipt acceptance must require a matching started permit once permit-enabled deletion history exists, including during holds');
$need(str_contains($control, 'DELETION_PROTOCOL_VERSION=2') && str_contains($control, 'deletion_protocol_unsupported') && str_contains($control, "(string)(\$receiptEvidence['authorisation_id']??'')===\$permit") && str_contains($control, "(bool)(\$receiptEvidence['archive_deleted']??false)===\$scope"), 'Deletion authorization must require explicit protocol v2 operations and correlate in-flight markers with permit-scoped receipts');
$need(str_contains($control, "(bool)(\$startEvidence['delete_archive']??false)===\$archiveDeleted") && str_contains($control, "applyTransitionLocked(\$locked,'source_deleted','source_deleted',\$expectedState,\$idempotency,\$digest,\$source,\$payload,0,'source_deleted',\$holdActive,\$extra)") && str_contains($control, '&&!$force'), 'Completion receipts proven by a started permit must be recorded even during a hold without authorizing new deletion');
$need(str_contains($read('src/Admin/Controller/RecordingOperationsController.php'), 'legalHoldStatus') && str_contains($read('src/Admin/Controller/RecordingOperationsController.php'), 'legal_hold_applied_deletion_in_progress'), 'Admin legal-hold action must report deletion-in-progress outcome honestly');
$need(str_contains($worker, 'beginDeletionAuthorisation') && str_contains($worker, 'assertArchiveIdentity') && str_contains($worker, 'deletionFailureOutcome') && str_contains($worker, 'outboxByIdempotencyKey') && str_contains($worker, 'recording_deletion_authorisation_expired') && str_contains($worker, 'missing_recovery') && str_contains($worker, 'operation_authorisation_id') && str_contains($worker, 'operation_source_missing') && str_contains($worker, 'archive->delete($objectKey, $archiveAuthExpires, (string) $confirmation[\'destination_sha256\'], (int) $asset[\'bytes\'], (string) $confirmation[\'durable_commit_receipt\'])') && str_contains($worker, 'unlinkPreparedSource($path, $relative, $row, $this->rowHash($row, $asset), $asset, $authExpires)') && str_contains($worker, 'originalPermit') && str_contains($worker, 'operation_authorisation_id\' => null'), 'Recorder must enforce two-phase authorization expiry at actual unlink, correlate and preserve permits across recovery, fail resume-aware and reuse persisted acknowledgements');
$need(str_contains($worker, 'handleReconcile') && str_contains($worker, 'deletionCreate((string) $updated[\'recording_uid\']'), 'Versioned release reconciliation must resume existing held deletion work without creating work');
$need(str_contains($read('../services/infra/pi-archive-shell.py'), 'archive_deletion_deadline_expired') && str_contains($read('../services/infra/pi-archive-shell.py'), 'archive_parent_missing') && str_contains($read('../services/infra/pi-archive-shell.py'), 'archive_probe_unavailable'), 'Pi archive helper must enforce deletion deadline and fail closed on inaccessible probes');
$rsyncSource = $read('../services/recorder-archiver/src/Archive/RsyncArchiveAdapter.php');
$need(str_contains($read('../services/recorder-archiver/src/Archive/LocalArchiveAdapter.php'), 'archive_parent_missing') && str_contains($read('../services/recorder-archiver/src/Archive/LocalArchiveAdapter.php'), 'archive_deletion_deadline_expired') && str_contains($read('../services/recorder-archiver/src/Archive/LocalArchiveAdapter.php'), 'archive_object_identity_mismatch') && str_contains($rsyncSource, 'archive_probe_invalid') && str_contains($rsyncSource, 'archive_delete_identity_required'), 'Local and rsync archive adapters must distinguish operational probe errors from verified absence, enforce deadlines and confirmed object identity');
$need(strpos($rsyncSource, 'dirname($temporaryKey)') !== false && strpos($rsyncSource, 'dirname($temporaryKey)') < strpos($rsyncSource, "\$probe = \$this->helper(['op' => 'probe'"), 'Rsync transfer must create parent directories before probing a fresh destination');
$need(str_contains($read('../services/infra/pi-archive-shell.py'), 'archive_object_identity_mismatch') && str_contains($read('../services/infra/pi-archive-shell.py'), 'stat.S_ISREG'), 'Pi archive delete must verify confirmed digest/receipt identity immediately before unlink');
$need(str_contains($rsyncSource, "'op' => 'delete_v2'") && str_contains($read('../services/infra/pi-archive-shell.py'), 'if op == "delete_v2":') && !str_contains($read('../services/infra/pi-archive-shell.py'), 'if op == "delete":'), 'Destructive archive deletion must use versioned delete_v2 rejected by legacy Pi helpers');
$need(str_contains($worker, 'recording_source_authorisation_missing') && str_contains($worker, 'recording_archive_authorisation_missing') && str_contains($worker, 'recording_source_probe_unavailable') && str_contains($worker, 'sourceProbe(') && str_contains($worker, 'deletionFailureOutcome($deletionId, (int) $deletion[\'version\'], $tokenDigest, Support::safeReason($message), gmdate(\'Y-m-d H:i:s\', $this->clock->now() + $delay), $state, $receiptOnlyMode)'), 'Recovery must require persisted permits and verified source absence, keep receipt-only recovery retryable during holds, and bound ambiguous failures');
$need(str_contains($recorderRepository, "operation_phase='' AND EXISTS") && str_contains($recorderRepository, 'bool $receiptOnly = false'), 'Deletion parking must not strand prepared recovery and failure outcome must distinguish receipt-only retries');

$piHelper = $read('../services/infra/pi-archive-shell.py');
$need(str_contains($piHelper, 'identity()') && str_contains($piHelper, 'archive_file_missing'), 'Pi archive probe/verify/delete operations must verify the mount marker and identity');
$provision = $read('../services/infra/mbox-provision.sh');
$need(str_contains($provision, 'pi-archive-shell.py') && str_contains($provision, 'install -m 0755 -o root -g root'), 'Pi provisioning must install the repository helper as root-owned executable');
$need(str_contains($provision, 'pi_archive_forced_command') && str_contains($provision, 'DZN_ARCHIVE_ROOT=%s DZN_ARCHIVE_MARKER=%s DZN_ARCHIVE_RSYNC_BINARY=%s DZN_ARCHIVE_LOG=%s'), 'Pi provisioning must generate a forced command binding root, marker, rsync binary and private log');
$need(str_contains($provision, 'pi-archive-provision.py') && str_contains($provision, 'pi_archive_run_helper ensure-dir') && str_contains($provision, 'pi_archive_run_helper ensure-log'), 'Pi provisioning must use no-follow helper primitives for directories and logs');
$need(!str_contains($provision, 'command="/usr/bin/rrsync'), 'Pi provisioning must not install the retired rrsync forced command');
$need(str_contains($provision, '--render-forced-command') && str_contains($provision, '--validate-authorized-keys'), 'Pi provisioning must offer forced-command rendering and authorized_keys validation modes');
$need(str_contains($provision, 'DZN_ARCHIVE_SSH_PUBLIC_KEY') && str_contains($provision, 'pi_archive_run_helper validate-authorized-keys'), 'Pi provisioning must install and validate the managed authorized_keys entry');
$need(!str_contains($provision, 'chown "$account:$account" "$log_path"') && !str_contains($provision, 'mkdir -p "$(dirname "$key_file")"') && !str_contains($provision, 'head -n 1 "${key_file}.pub"'), 'Pi provisioning must not apply root metadata or read account-writable paths through symlink-following shell operations');
$need(str_contains($provision, 'DZN_ARCHIVE_ROOT:-/mnt/mbox/DelnavazanRecordings'), 'Pi provisioning default root must align with the recorder and helper');
$provisionHelper = $read('../services/infra/pi-archive-provision.py');
$need(str_contains($provisionHelper, 'O_NOFOLLOW') && str_contains($provisionHelper, 'dir_fd=') && str_contains($provisionHelper, 'os.fchown') && str_contains($provisionHelper, 'os.fchmod') && str_contains($provisionHelper, 'os.replace'), 'Pi provisioning filesystem helper must use no-follow descriptor-relative operations and atomic replacement');
$need(str_contains($provisionHelper, 'refusing symlinked or non-directory path component') && str_contains($provisionHelper, 'refusing symlink or non-regular authorized_keys') && str_contains($provisionHelper, 'refusing symlink or non-regular log path'), 'Pi provisioning helper must fail closed on symlink/non-regular paths');
$need(str_contains($piHelper, 'os.environ.get("DZN_ARCHIVE_ROOT", "/mnt/mbox/DelnavazanRecordings")') && str_contains($piHelper, 'os.environ.get("DZN_ARCHIVE_MARKER", "/mnt/mbox/.delnavazan-mount")'), 'Pi helper default root and marker must align with provisioning and recorder defaults');
$need(!str_contains($piHelper, '/tmp/dzn-archive-shell.log') && !str_contains($piHelper, 'CMD='), 'Pi helper must not write raw SSH commands to /tmp');
$need(str_contains($piHelper, 'def audit') && str_contains($piHelper, 'os.fchmod(fd, 0o600)') && str_contains($piHelper, 'AUDIT_KINDS'), 'Pi helper log must be mode-0600 redacted operation labels');
$need(str_contains($piHelper, 'DZN_ARCHIVE_RSYNC_BINARY') && str_contains($piHelper, 'os.chdir(ROOT)') && str_contains($piHelper, 'identity()'), 'Pi helper rsync/mkdir paths must be mounted-root verified and explicit');
$provisionTests = $read('../services/tests/pi-archive-provisioning.php');
$need(str_contains($read('../services/tests/run-all.sh'), 'pi-archive-provisioning.php') && str_contains($provisionTests, 'linked-log') && str_contains($provisionTests, 'dangling-log') && str_contains($provisionTests, 'linked-keys') && str_contains($provisionTests, 'sentinel-pub') && str_contains($provisionTests, 'wrong-mode') && str_contains($provisionTests, 'duplicate') && str_contains($provisionTests, 'missing'), 'Pi provisioning fixture must cover symlink/dangling log, symlinked key/pub, wrong-mode, duplicate/missing managed-line rejection and fixture execution');

if ($fail) {
    echo "Recording archive contract failed:\n- " . implode("\n- ", $fail) . "\n";
    exit(1);
}
echo "Recording archive contract passed\n";
