<?php
/** Static contract for the Google Meet recording retention, naming, transcript and Mbox pipeline. */
(static function (): void {
    $root = dirname(__DIR__, 2);
    $read = static function (string $relative) use ($root): string {
        $path = $root . '/' . $relative;
        if (!is_file($path)) throw new RuntimeException('Missing source file: ' . $relative);
        return (string) file_get_contents($path);
    };
    $check = static function (string $label, bool $condition): void {
        if (!$condition) throw new RuntimeException('Google Meet recording retention contract failed: ' . $label);
    };
    $api = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceApiClient.php');
    $rule = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomRule.php');
    $service = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingRetentionService.php');
    $rules = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingRetentionRule.php');
    $naming = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingNamingRule.php');
    $metadata = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingMetadataBuilder.php');
    $mbox = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingMboxArchive.php');
    $repo = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceRepository.php');
    $worker = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceWorker.php');
    $classroom = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomService.php');
    $migration = $read('platform/src/Core/Infrastructure/Migration/Migrator.php');
    $access = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingAccessService.php');
    $playback = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingPlaybackController.php');
    $runbook = $read('docs/MEET-RECORDING-RUNBOOK.md');

    foreach (array('listTranscripts', 'listTranscriptEntries', 'renameDriveFile', 'deleteDriveFile', 'downloadDriveFile') as $method) {
        $check('official API method exists: ' . $method, str_contains($api, 'function ' . $method . '('));
    }
    $check('Drive rename is a bounded PATCH', str_contains($api, "'PATCH','/drive/v3/files/'") && str_contains($api, "'name'=>\$clean"));
    $check('Drive delete uses the official files endpoint', str_contains($api, "'DELETE','/drive/v3/files/'"));
    $check('transcript entries are retrieved through Meet API', str_contains($api, '/transcripts?pageSize=100') && str_contains($api, '/entries'));
    $check('organizer Drive write scope is requested for retention', str_contains($rule, "'https://www.googleapis.com/auth/drive'") && !str_contains($rule, 'drive.readonly'));
    $check('auto transcription is enabled with recording', substr_count($classroom, "'transcriptionConfig'=>array('autoTranscriptionGeneration'") >= 2 && substr_count($classroom, 'config.artifactConfig.transcriptionConfig.autoTranscriptionGeneration') >= 2);
    $check('short recording threshold is five minutes', str_contains($rules, 'SHORT_MAX_SECONDS=300') && str_contains($rules, 'durationMs') && str_contains($rules, 'shortDeletionDecision'));
    $check('short deletion requires private visibility, legal-hold clearance and owner proof', str_contains($rules, 'privacy_not_verified') && str_contains($rules, 'legal_hold_active') && str_contains($rules, 'owner_not_organizer') && str_contains($rules, 'delete_capability_missing'));
    $check('archived deletion requires matching uploaded integrity evidence', str_contains($rules, 'archivedDeletionDecision') && str_contains($rules, 'archive_integrity_verified') && str_contains($rules, 'destination_verified') && str_contains($rules, 'hash_equals'));
    $check('naming rule uses Instrument – Term – Lesson', str_contains($naming, "SEPARATOR=' – '") && str_contains($naming, 'termNumber') && str_contains($naming, 'lessonNumber') && str_contains($naming, "'.mp4'"));
    $check('metadata builder emits tags and searchable index', str_contains($metadata, 'meet_recording_metadata_v1') && str_contains($metadata, 'search_index') && str_contains($metadata, "instrument:'") && str_contains($metadata, "'term:'") && str_contains($metadata, "'lesson:'"));
    $check('transcript document is normalised and hashed', str_contains($metadata, 'meet_recording_transcript_v1') && str_contains($metadata, 'hash(\'sha256\'') && str_contains($metadata, 'plain_text'));
    $check('Mbox archive is confined to the mount marker and instrument folder', str_contains($mbox, '/mnt/mbox/DelnavazanRecordings') && str_contains($mbox, '.delnavazan-mount') && str_contains($mbox, 'meet-recordings/') && str_contains($mbox, 'mount_marker_missing'));
    $check('Mbox store writes atomically and verifies SHA-256 and size', str_contains($mbox, '.part') && str_contains($mbox, "chmod(") && str_contains($mbox, "fsync(") && str_contains($mbox, 'verifyObject') && str_contains($mbox, 'hash_equals'));
    $check('retention service rechecks privacy and consent before processing', str_contains($service, 'driveFilePermissions') && str_contains($service, 'MeetRecordingPrivacyRule::classify') && str_contains($service, 'lessonRecordingEligibility') && str_contains($service, 'LEGAL_HOLD_OPTION_PREFIX') && str_contains($service, 'research_allowed'));
    $check('retention service renames, transcribes, generates metadata and archives to Mbox', str_contains($service, 'renameDriveFile') && str_contains($service, 'resolveTranscript') && str_contains($service, 'MeetRecordingMetadataBuilder::build') && str_contains($service, '->store(') && str_contains($service, 'verifyObject'));
    $check('retention service persists archive confirmation before deleting original', str_contains($service, 'insertRecordingArchiveConfirmation') && str_contains($service, 'deleteArchivedOriginal') && str_contains($service, 'archivedDeletionDecision') && str_contains($service, 'deleteDriveFile') && str_contains($service, 'shortDeletionDecision'));
    $check('archive verification occurs before original delete call in source', strpos($service, 'verifyObject($videoKey') !== false && strpos($service, 'deleteDriveFile') > strpos($service, 'verified'));
    $check('retention repository persists processing, events and confirmations', str_contains($repo, 'dueRecordingRetentionArtifacts') && str_contains($repo, 'recordingNamingContext') && str_contains($repo, 'meet_recording_processing') && str_contains($repo, 'meet_recording_archive_confirmations') && str_contains($repo, 'meet_recording_processing_events'));
    $check('migration 102 installs and verifies retention authority', str_contains($migration, '102_meet_recording_retention') && str_contains($migration, 'install_meet_recording_retention') && str_contains($migration, 'verify_meet_recording_retention_schema') && str_contains($migration, 'meet_recording_archive_confirmations'));
    $check('retention authority is append-only and rejects plaintext provider secrets', str_contains($migration, 'must be append-only') && str_contains($migration, "meet_recording_processing_events") && str_contains($migration, "meet_recording_archive_confirmations") && str_contains($migration, 'access_token'));
    $check('worker runs retention after reconciliation', str_contains($worker, 'MeetRecordingRetentionService') && str_contains($worker, 'processDue(10)') && str_contains($worker, 'dzn_meet_recording_retention_failed'));
    $check('access decision preserves archive playback behind the same authorization', str_contains($access, 'recordingProcessingForArtifact') && str_contains($access, 'archive_object_key') && str_contains($access, 'source_deleted_at') && str_contains($playback, 'existingPath') && str_contains($playback, 'streamArchive'));
    $check('existing access restrictions remain in playback', str_contains($playback, 'MeetRecordingAccessService') && str_contains($playback, 'access_purpose') && !str_contains($playback, 'webViewLink') && !str_contains($playback, 'exportUri'));
    $check('runbook documents the automated retention pipeline', str_contains($runbook, 'MeetRecordingRetentionService') && str_contains($runbook, 'shorter than five minutes') && str_contains($runbook, 'Instrument – Term Number – Lesson Number') && str_contains($runbook, 'autoTranscriptionGeneration') && str_contains($runbook, 'meet-recordings/') && str_contains($runbook, 'SHA-256') && str_contains($runbook, 'auth/drive'));
})();
