<?php
/** Pure unit checks for the Google Meet recording retention pipeline. */
(static function (): void {
    $root = dirname(__DIR__, 2);
    foreach (array(
        'MeetRecordingRetentionRule.php',
        'MeetRecordingPrivacyRule.php',
        'MeetRecordingNamingRule.php',
        'MeetRecordingMetadataBuilder.php',
        'MeetRecordingMboxArchive.php',
    ) as $file) require_once $root . '/platform/src/Integrations/GoogleWorkspace/' . $file;
    $assert = static function (bool $condition, string $message): void {
        if (!$condition) throw new RuntimeException('Meet recording retention unit failed: ' . $message);
    };
    $rule = \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingRetentionRule::class;
    $naming = \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingNamingRule::class;
    $metadata = \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingMetadataBuilder::class;
    $archive = \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingMboxArchive::class;
    $privacy = \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingPrivacyRule::class;

    // Duration and short threshold.
    $assert($rule::SHORT_MAX_SECONDS === 300, 'Short threshold must be five minutes.');
    $assert($rule::isShort(299999), '299.999 seconds is short.');
    $assert(!$rule::isShort(300000), 'Exactly five minutes is not short.');
    $assert(!$rule::isShort(null) && !$rule::isShort(0), 'Unknown duration is never short.');
    $assert($rule::durationMs('2026-12-16 10:00:00', '2026-12-16 10:03:20') === 200000, 'Artifact times derive duration.');
    $assert($rule::durationMs('2026-12-16 10:00:00', '2026-12-16 10:06:00', array('videoMediaMetadata' => array('durationMillis' => 120000))) === 120000, 'Drive media duration wins.');
    $assert($rule::durationMs('bad', '2026-12-16 10:01:00') === null, 'Invalid times yield unknown duration.');

    $shortContext = array(
        'state' => 'FILE_GENERATED',
        'duration_ms' => 90000,
        'privacy_state' => $privacy::VERIFIED_PRIVATE,
        'legal_hold' => false,
        'drive_file_id' => 'drive_file_1234567890',
        'mime_type' => 'video/mp4',
        'size' => 1024,
        'capabilities' => array('canDelete' => true),
        'owners' => array(array('emailAddress' => 'classroom@delnavazan.com')),
        'organizer_email' => 'classroom@delnavazan.com',
    );
    $short = $rule::shortDeletionDecision($shortContext);
    $assert($short['allowed'] && $short['reason'] === 'short_recording_policy', 'Safe short delete is allowed.');
    foreach (array(
        array(array('privacy_state' => 'public_shared'), 'privacy_not_verified'),
        array(array('legal_hold' => true), 'legal_hold_active'),
        array(array('capabilities' => array('canDelete' => false)), 'delete_capability_missing'),
        array(array('organizer_email' => 'other@example.test'), 'owner_not_organizer'),
        array(array('duration_ms' => 300000), 'recording_not_short'),
        array(array('state' => 'STARTED'), 'recording_not_ended'),
    ) as $case) {
        $decision = $rule::shortDeletionDecision(array_merge($shortContext, $case[0]));
        $assert(!$decision['allowed'] && $decision['reason'] === $case[1], 'Short delete must deny: ' . $case[1]);
    }

    // Upload integrity gate before deleting an archived original.
    $sha = hash('sha256', 'video');
    $archivedContext = array(
        'privacy_state' => $privacy::VERIFIED_PRIVATE,
        'legal_hold' => false,
        'drive_file_id' => 'drive_file_1234567890',
        'source_sha256' => $sha,
        'source_bytes' => 5,
        'destination_verified' => true,
        'confirmation' => array(
            'object_key' => 'meet-recordings/piano/term-1/lesson-3/REC123/Piano – 1 – 3.mp4',
            'source_sha256' => $sha,
            'destination_sha256' => $sha,
            'source_bytes' => 5,
            'destination_bytes' => 5,
            'verified_at' => '2026-12-16 10:00:00',
        ),
    );
    $archived = $rule::archivedDeletionDecision($archivedContext);
    $assert($archived['allowed'] && $archived['reason'] === 'archive_integrity_verified', 'Verified archive allows original delete.');
    $bad = $archivedContext;
    $bad['confirmation']['destination_sha256'] = hash('sha256', 'other');
    $assert(!$rule::archivedDeletionDecision($bad)['allowed'], 'Different destination digest blocks delete.');
    $bad = $archivedContext;
    $bad['confirmation']['destination_bytes'] = 6;
    $assert(!$rule::archivedDeletionDecision($bad)['allowed'], 'Different destination size blocks delete.');
    $bad = $archivedContext;
    $bad['destination_verified'] = false;
    $assert(!$rule::archivedDeletionDecision($bad)['allowed'], 'Unverified destination blocks delete.');
    $bad = $archivedContext;
    $bad['confirmation'] = null;
    $assert(!$rule::archivedDeletionDecision($bad)['allowed'], 'Missing confirmation blocks delete.');
    $assert($rule::nextAttemptAt(1, 1000) === 1300, 'First retry backoff is 300 seconds.');
    $assert($rule::nextAttemptAt(20, 1000) === 22600, 'Backoff is capped at six hours.');
    $assert($rule::retryable(7) && !$rule::retryable(8), 'Retry cap is enforced.');

    // Naming and metadata.
    $assert($naming::title('Piano', 1, 3) === 'Piano – 1 – 3', 'Canonical title uses en dashes.');
    $assert($naming::fileName('Piano', 1, 3) === 'Piano – 1 – 3.mp4', 'Canonical filename uses .mp4.');
    $assert($naming::title('Setar / Tar', 2, 10) === 'Setar - Tar – 2 – 10', 'Unsafe filename characters are replaced.');
    $assert($naming::slug('Piano') === 'piano', 'ASCII instrument slug.');
    $assert(str_starts_with($naming::slug('پیانو'), 'instrument-'), 'Non-ASCII slug falls back to deterministic hash.');
    $contextTitle = $naming::contextTitle(array('instrument_name_fa' => '', 'instrument_name_en' => 'Violin', 'term_sequence_number' => 4, 'lesson_sequence_number' => 7));
    $assert($contextTitle === 'Violin – 4 – 7', 'Naming context falls back to English instrument name.');

    $entries = array(
        array('participant' => 'Teacher', 'text' => 'Hello', 'languageCode' => 'en', 'startTime' => '2026-12-16T10:00:00Z', 'endTime' => '2026-12-16T10:00:02Z'),
        array('participant' => 'Student', 'text' => 'Salam', 'languageCode' => 'fa', 'startTime' => '2026-12-16T10:00:03Z', 'endTime' => '2026-12-16T10:00:04Z'),
    );
    $transcript = $metadata::transcriptDocument('conferenceRecords/c1/transcripts/t1', $entries, 'FILE_GENERATED');
    $assert($transcript['entry_count'] === 2 && str_contains($transcript['plain_text'], 'Teacher: Hello') && str_contains($transcript['plain_text'], 'Student: Salam'), 'Transcript entries are normalised.');
    $assert(in_array('en', $transcript['languages'], true) && in_array('fa', $transcript['languages'], true), 'Transcript languages captured.');
    $assert(strlen($transcript['sha256']) === 64, 'Transcript has a SHA-256 digest.');
    $built = $metadata::build(array(
        'instrument_name' => 'Piano',
        'instrument_folder' => 'piano',
        'term_number' => 1,
        'lesson_number' => 3,
        'title' => 'Piano – 1 – 3',
        'file_name' => 'Piano – 1 – 3.mp4',
        'duration_ms' => 600000,
        'instrument_id' => 4,
        'instrument_uid' => '01INSTRUMENT000000000000000',
        'lesson_uid' => '01LESSON0000000000000000000',
        'course_uid' => '01COURSE0000000000000000000',
        'lesson_type' => 'regular',
        'recording_uid' => '01RECORDING0000000000000000',
        'start_time' => '2026-12-16 10:00:00',
        'end_time' => '2026-12-16 10:10:00',
        'privacy_state' => $privacy::VERIFIED_PRIVATE,
        'consent_model' => 'default_on_research_opt_in',
        'consent_eligible' => true,
        'research_allowed' => false,
        'consent_snapshot_digest' => str_repeat('a', 64),
    ), array(
        'state' => 'retrieved',
        'name' => 'conferenceRecords/c1/transcripts/t1',
        'entry_count' => $transcript['entry_count'],
        'languages' => $transcript['languages'],
        'sha256' => $transcript['sha256'],
        'plain_text' => $transcript['plain_text'],
    ), 1765880000);
    $assert($built['metadata']['title'] === 'Piano – 1 – 3', 'Metadata carries canonical title.');
    $assert(in_array('instrument:piano', $built['tags'], true) && in_array('term:1', $built['tags'], true) && in_array('lesson:3', $built['tags'], true), 'Metadata tags include instrument, term and lesson.');
    $assert(in_array('transcript:available', $built['tags'], true) && in_array('research:not_allowed', $built['tags'], true), 'Metadata tags reflect transcript and research state.');
    $assert(str_contains($built['search_index'], 'Piano – 1 – 3') && str_contains($built['search_index'], 'Teacher: Hello'), 'Search index includes metadata and transcript text.');
    $assert(!str_contains($built['metadata_json'], '@') && $built['metadata_sha256'] === hash('sha256', $built['metadata_json']), 'Metadata excludes emails and is content-addressed.');

    // Mbox atomic archive and integrity verification.
    $tmp = sys_get_temp_dir() . '/dzn-meet-retention-' . bin2hex(random_bytes(6));
    mkdir($tmp . '/root', 0700, true);
    try {
        $missing = new $archive($tmp . '/root', $tmp . '/marker');
        $availability = $missing->availability();
        $assert(!$availability['available'] && $availability['reason'] === 'mount_marker_missing', 'Missing Mbox marker fails closed.');
        file_put_contents($tmp . '/marker', 'mbox-test-node');
        $mbox = new $archive($tmp . '/root', $tmp . '/marker');
        $availability = $mbox->availability();
        $assert($availability['available'] && $availability['node_identity'] === 'mbox-test-node', 'Mbox availability reports mount identity.');
        $source = $tmp . '/source.mp4';
        $bytes = 'synthetic video payload';
        file_put_contents($source, $bytes);
        $sourceSha = hash('sha256', $bytes);
        $key = $mbox->objectKey('piano', 1, 3, '01RECORDING0000000000000000', 'Piano – 1 – 3.mp4');
        $assert($key === 'meet-recordings/piano/term-1/lesson-3/01RECORDING0000000000000000/Piano – 1 – 3.mp4', 'Mbox object key uses instrument folder and canonical filename.');
        $stored = $mbox->store($key, $source, $sourceSha, strlen($bytes), array(
            'metadata' => $built['metadata_json'],
            'transcript' => $transcript['json'],
        ), array('title' => 'Piano – 1 – 3'));
        $assert($stored['verified'] && $stored['object_key'] === $key && $stored['bytes'] === strlen($bytes) && $stored['sha256'] === $sourceSha, 'Mbox store verifies bytes and digest.');
        $assert(isset($stored['sidecar_keys']['metadata.json'], $stored['sidecar_keys']['transcript.json'], $stored['manifest_key']), 'Mbox writes metadata, transcript and manifest sidecars.');
        $assert($mbox->verifyObject($key, strlen($bytes), $sourceSha), 'Stored Mbox object verifies.');
        $assert(!$mbox->verifyObject($key, strlen($bytes) + 1, $sourceSha), 'Wrong size fails Mbox verification.');
        $assert($mbox->existingPath($key) !== null, 'Existing archive path resolves inside root.');
        $again = $mbox->store($key, $source, $sourceSha, strlen($bytes), array('metadata' => $built['metadata_json'], 'transcript' => $transcript['json']), array('title' => 'Piano – 1 – 3'));
        $assert($again['verified'] && $again['sha256'] === $sourceSha, 'Mbox store is idempotent for same content.');
        $changed = $tmp . '/changed.mp4';
        file_put_contents($changed, 'different payload');
        $conflict = false;
        try { $mbox->store($key, $changed, hash('sha256', 'different payload'), strlen('different payload'), array(), array('title' => 'Piano – 1 – 3')); }
        catch (RuntimeException $error) { $conflict = $error->getMessage() === 'mbox_archive_conflict'; }
        $assert($conflict, 'Conflicting archive content is refused.');
        $escape = false;
        try { $mbox->store('../escape.mp4', $source, $sourceSha, strlen($bytes), array(), array()); }
        catch (Throwable $error) { $escape = str_contains($error->getMessage(), 'archive_key_invalid') || str_contains($error->getMessage(), 'mbox_archive_conflict') || str_contains($error->getMessage(), 'mbox_archive_unavailable'); }
        $assert($escape, 'Archive keys outside the root are refused.');
    } finally {
        if (is_dir($tmp)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $item) { $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); }
            rmdir($tmp);
        }
    }
})();
