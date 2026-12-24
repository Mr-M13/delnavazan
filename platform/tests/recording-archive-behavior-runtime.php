<?php
/**
 * Disposable WordPress/MariaDB behavioural proof for recording authority, lifecycle, archive
 * reconciliation, withdrawal and playback.
 */
if (getenv('DZN_RECORDING_ARCHIVE_BEHAVIOR_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Recording archive behavior runtime refused.\n");
    exit(1);
}
use Delnavazan\Platform\Core\Application\ConsentPurposeRegistry;
use Delnavazan\Platform\Core\Application\ConsentWithdrawalService;
use Delnavazan\Platform\Core\Application\MlDatasetEligibilityService;
use Delnavazan\Platform\Core\Application\Recording\RecordingControlPlane;
use Delnavazan\Platform\Core\Application\Recording\RecordingFeatureFlags;
use Delnavazan\Platform\Core\Application\Recording\RecordingInvalidationListener;
use Delnavazan\Platform\Core\Application\Recording\RecordingLifecycle;
use Delnavazan\Platform\Core\Application\Recording\RecordingPlaybackGrantService;
use Delnavazan\Platform\Core\Application\Recording\RecordingSignature;
use Delnavazan\Platform\Core\Application\RecordingDecisionAuthorityService;
use Delnavazan\Platform\Core\Application\RecordingNoticePublicationService;
use Delnavazan\Platform\Core\Support\Identifier;

defined('DZN_RECORDING_CAPTURE_STAGING_ENABLED') || define('DZN_RECORDING_CAPTURE_STAGING_ENABLED', true);
defined('DZN_RECORDING_SERVICE_SECRET') || define('DZN_RECORDING_SERVICE_SECRET', str_repeat('r', 64));
defined('DZN_RECORDING_SERVICE_KEY_ID') || define('DZN_RECORDING_SERVICE_KEY_ID', 'test-recorder-v1');
defined('DZN_RECORDING_PLAYBACK_SECRET') || define('DZN_RECORDING_PLAYBACK_SECRET', str_repeat('p', 64));
defined('DZN_RECORDING_PLAYBACK_KEY_ID') || define('DZN_RECORDING_PLAYBACK_KEY_ID', 'test-playback-v1');
defined('DZN_RECORDING_PLAYBACK_GATEWAY_URL') || define('DZN_RECORDING_PLAYBACK_GATEWAY_URL', 'https://playback.test');
defined('DZN_MBOX_CONFIRMATION_SECRET') || define('DZN_MBOX_CONFIRMATION_SECRET', str_repeat('m', 64));
defined('DZN_MBOX_CONFIRMATION_KEY_ID') || define('DZN_MBOX_CONFIRMATION_KEY_ID', 'mbox-archive-v1');

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$now = gmdate('Y-m-d H:i:s');
function dzn_ra_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function dzn_ra_user(string $label): int {
    $id = wp_insert_user(array('user_login' => 'dzn-ra-' . $label . '-' . substr(Identifier::uid(), 0, 8), 'user_pass' => wp_generate_password(24), 'user_email' => 'dzn-ra-' . $label . '-' . substr(Identifier::uid(), 0, 8) . '@example.invalid', 'role' => 'subscriber'));
    if (is_wp_error($id) || (int) $id < 1) throw new RuntimeException('fixture user failed');
    return (int) $id;
}
function dzn_ra_teacher(string $name): int {
    global $wpdb; $p = $wpdb->prefix . 'dzn_'; $now = gmdate('Y-m-d H:i:s');
    if ($wpdb->insert($p . 'teachers', array('uid' => Identifier::uid(), 'reference_code' => 'T-' . substr(Identifier::uid(), 0, 12), 'status' => 'active', 'display_name' => $name, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1)) === false) throw new RuntimeException('teacher fixture: ' . $wpdb->last_error);
    return (int) $wpdb->insert_id;
}
function dzn_ra_student(string $name, string $capacity): int {
    global $wpdb; $p = $wpdb->prefix . 'dzn_'; $now = gmdate('Y-m-d H:i:s');
    if ($wpdb->insert($p . 'students', array('uid' => Identifier::uid(), 'reference_code' => 'S-' . substr(Identifier::uid(), 0, 12), 'status' => 'active', 'display_name' => $name, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1)) === false) throw new RuntimeException('student fixture: ' . $wpdb->last_error);
    $id = (int) $wpdb->insert_id;
    if ($wpdb->insert($p . 'student_acceptance_capacity_classifications', array('uid' => Identifier::uid(), 'student_id' => $id, 'classification' => $capacity, 'verification_basis' => 'synthetic_runtime_fixture', 'evidence_channel' => 'runtime_fixture', 'evidence_reference' => 'recording-archive', 'evidence_at' => $now, 'classified_at' => $now, 'classified_by' => 1, 'created_at' => $now, 'created_by' => 1)) === false) throw new RuntimeException('capacity fixture: ' . $wpdb->last_error);
    $wpdb->update($p . 'students', array('current_acceptance_capacity_classification_id' => (int) $wpdb->insert_id), array('id' => $id));
    return $id;
}
function dzn_ra_link_teacher(int $teacher, int $user): void {
    global $wpdb; $p = $wpdb->prefix . 'dzn_'; $now = gmdate('Y-m-d H:i:s');
    if ($wpdb->insert($p . 'teacher_principal_links', array('teacher_id' => $teacher, 'wordpress_user_id' => $user, 'status' => 'active', 'linked_at' => $now, 'linked_by' => 1)) === false) throw new RuntimeException('teacher link: ' . $wpdb->last_error);
}
function dzn_ra_link_student(int $student, int $user): void {
    global $wpdb; $p = $wpdb->prefix . 'dzn_'; $now = gmdate('Y-m-d H:i:s');
    if ($wpdb->insert($p . 'student_principal_links', array('student_id' => $student, 'wordpress_user_id' => $user, 'status' => 'active', 'linked_at' => $now, 'linked_by' => 1, 'link_sequence' => 1, 'active_slot' => 1, 'version' => 1, 'verification_basis' => 'synthetic_runtime_fixture', 'evidence_channel' => 'runtime_fixture', 'evidence_reference' => 'recording-archive', 'evidence_at' => $now, 'updated_at' => $now, 'updated_by' => 1)) === false) throw new RuntimeException('student link: ' . $wpdb->last_error);
}
function dzn_ra_lesson(int $teacher, int $student): array {
    global $wpdb; $p = $wpdb->prefix . 'dzn_'; $now = gmdate('Y-m-d H:i:s');
    $start = gmdate('Y-m-d H:i:s', time() + 300); $end = gmdate('Y-m-d H:i:s', time() + 360);
    $lessonUid = Identifier::uid();
    if ($wpdb->insert($p . 'lessons', array('uid' => $lessonUid, 'student_id' => $student, 'teacher_id' => $teacher, 'course_id' => 1, 'lesson_type' => 'standard', 'status' => 'scheduled', 'record_model' => 'canonical_term_lesson_v1', 'lifecycle_state' => 'authorised', 'current_schedule_version_id' => 0, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1)) === false) throw new RuntimeException('lesson fixture ' . $wpdb->last_error);
    $lessonId = (int) $wpdb->insert_id;
    $scheduleUid = Identifier::uid();
    if ($wpdb->insert($p . 'canonical_lesson_schedule_versions', array(
        'uid' => $scheduleUid, 'lesson_id' => $lessonId, 'version_number' => 1, 'applicable_slot' => 1,
        'enrolment_id' => 1, 'term_id' => 1, 'teacher_assignment_id' => 1, 'teacher_id' => $teacher,
        'starts_at_utc' => $start, 'ends_at_utc' => $end, 'duration_minutes' => 1, 'buffer_minutes' => 0,
        'duration_source' => 'course_default', 'occupied_ends_at_utc' => $end, 'schedule_timezone' => 'UTC',
        'local_wall_date' => substr($start, 0, 10), 'local_wall_time' => substr($start, 11, 8),
        'availability_basis' => 'teacher_availability', 'reason_code' => 'scheduled', 'evidence_channel' => 'runtime_fixture',
        'evidence_reference_digest' => hash('sha256', 'schedule-' . $lessonId), 'evidence_at' => $now, 'created_at' => $now, 'created_by' => 1,
    )) === false) throw new RuntimeException('schedule fixture ' . $wpdb->last_error);
    $scheduleId = (int) $wpdb->insert_id;
    $wpdb->update($p . 'lessons', array('current_schedule_version_id' => $scheduleId), array('id' => $lessonId));
    return array('lesson_id' => $lessonId, 'lesson_uid' => $lessonUid, 'schedule_id' => $scheduleId, 'schedule_uid' => $scheduleUid);
}
function dzn_ra_health(array $overrides = array()): void {
    update_option(RecordingFeatureFlags::SERVICE_HEALTH_OPTION, array_merge(array(
        'received_at' => time(), 'ready' => true, 'storage_free_bytes' => 107374182400, 'storage_free_percent' => 50.0,
        'archive_mount_identity' => 'mbox-test-node', 'archive_available' => true, 'archive_free_bytes' => 1099511627776,
        'tailscale_connected' => true, 'secure_transport' => 'tailscale', 'secure_transport_connected' => true, 'egress_cpu_percent' => 4.0, 'egress_memory_bytes' => 134217728,
        'oldest_queue_age_seconds' => 0,
    ), $overrides), false);
}
function dzn_ra_event(RecordingControlPlane $control, array $payload): array {
    $envelope = RecordingSignature::sign($payload, DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::CALLBACK_AUDIENCE, time(), 300);
    return $control->handleCallback($envelope);
}
function dzn_ra_media_payload(string $uid, string $key, string $sha, int $bytes, int $durationMs = 60000): array {
    return array(
        'event' => 'media_verified', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => $key, 'source' => 'recorder',
        'media' => array('egress_complete' => true, 'file_closed' => true, 'format' => 'mp4', 'video_streams' => 1, 'audio_streams' => 1,
            'expected_video_streams' => 1, 'expected_audio_streams' => 1, 'video_codec' => 'h264', 'audio_codec' => 'aac',
            'duration_ms' => $durationMs, 'width' => 1280, 'height' => 720, 'source_bytes' => $bytes, 'size_stable' => true, 'sha256' => $sha, 'sync_offset_ms' => 0),
        'scheduled_duration_seconds' => 60,
    );
}
function dzn_ra_guardian_grant(int $student, int $user): int {
    global $wpdb; $p = $wpdb->prefix . 'dzn_'; $now = gmdate('Y-m-d H:i:s');
    if ($wpdb->insert($p . 'student_acceptance_authority_grants', array('uid' => Identifier::uid(), 'student_id' => $student, 'acting_wordpress_user_id' => $user, 'authority_type' => 'guardian_representative', 'authority_scope' => 'service_acceptance', 'state' => 'active', 'active_slot' => 1, 'effective_from' => $now, 'effective_until' => null, 'verification_basis' => 'synthetic_runtime_fixture', 'evidence_channel' => 'runtime_fixture', 'evidence_reference' => 'recording-archive', 'evidence_at' => $now, 'version' => 1, 'granted_at' => $now, 'granted_by' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1)) === false) throw new RuntimeException('guardian grant fixture: ' . $wpdb->last_error);
    return (int) $wpdb->insert_id;
}
function dzn_ra_completion(RecordingControlPlane $control, string $recordingUid, string $commandKey, string $result = 'completed'): array {
    $eventKey = hash('sha256', 'dzn-recorder-event|command_completed|' . $commandKey);
    return dzn_ra_event($control, array(
        'event' => 'command_completed', 'recording_uid' => $recordingUid, 'content_version' => 1,
        'command_idempotency_key' => $commandKey, 'result_code' => $result, 'completion_basis' => 'command_identity',
        'idempotency_key' => $eventKey, 'source' => 'recorder', 'occurred_at' => gmdate('Y-m-d H:i:s'),
    ));
}
function dzn_ra_signed_confirmation(string $uid, int $bytes, string $sha, int|string $confirmationTime): array {
    $confirmation = array(
        'recording_uid' => $uid, 'content_version' => 1,
        'source_bytes' => $bytes, 'destination_bytes' => $bytes,
        'source_sha256' => $sha, 'destination_sha256' => $sha,
        'archive_node_identity' => 'mbox-test-node', 'destination_object_key' => 'L/' . $uid . '/1/' . $sha . '.mp4',
        'durable_commit_receipt' => 'dev=1;ino=2;size=' . $bytes, 'confirmation_time' => $confirmationTime,
    );
    $confirmation['confirmation_signature'] = hash_hmac('sha256', DZN_MBOX_CONFIRMATION_KEY_ID . '|' . RecordingSignature::canonicalJson(array(
        'recording_uid' => $confirmation['recording_uid'], 'content_version' => $confirmation['content_version'],
        'source_bytes' => $confirmation['source_bytes'], 'destination_bytes' => $confirmation['destination_bytes'],
        'source_sha256' => $confirmation['source_sha256'], 'destination_sha256' => $confirmation['destination_sha256'],
        'archive_node_identity' => $confirmation['archive_node_identity'], 'destination_object_key' => $confirmation['destination_object_key'],
        'durable_commit_receipt' => $confirmation['durable_commit_receipt'], 'confirmation_time' => (string) $confirmation['confirmation_time'],
    )), DZN_MBOX_CONFIRMATION_SECRET);
    return $confirmation;
}
function dzn_ra_trigger(string $name, string $sql): void {
    global $wpdb;
    if ($wpdb->query($sql) === false) throw new RuntimeException('trigger fixture failed: ' . $wpdb->last_error);
}
function dzn_ra_drop_trigger(string $name): void {
    global $wpdb;
    $wpdb->query('DROP TRIGGER IF EXISTS `' . $name . '`');
}

dzn_ra_assert((string) DZN_PLATFORM_SCHEMA_VERSION === '66', 'behavior runtime requires the current package schema');
$noticeService = new RecordingNoticePublicationService();
$notice = array();
foreach (array(
    RecordingDecisionAuthorityService::AUDIENCE_TEACHER_TERMS => 'Approved teacher terms runtime notice text for the synthetic archive fixture.',
    RecordingDecisionAuthorityService::AUDIENCE_TEACHER_RECORDING => 'Approved teacher recording runtime notice text for the synthetic archive fixture.',
    RecordingDecisionAuthorityService::AUDIENCE_TEACHER_RESEARCH => 'Approved teacher research runtime notice text for the synthetic archive fixture.',
    RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RECORDING => 'Approved student recording runtime notice text for the synthetic archive fixture.',
    RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RESEARCH => 'Approved student research runtime notice text for the synthetic archive fixture.',
) as $audience => $body) $notice[$audience] = $noticeService->publish($audience, 'en', $body, 1);

$authority = new RecordingDecisionAuthorityService();
$control = new RecordingControlPlane();
$teacherUser = dzn_ra_user('teacher'); $teacher = dzn_ra_teacher('Recording Teacher'); dzn_ra_link_teacher($teacher, $teacherUser);
$studentUser = dzn_ra_user('student'); $student = dzn_ra_student('Recording Student', 'adult'); dzn_ra_link_student($student, $studentUser);
wp_set_current_user($teacherUser);

// Teacher consent is required before any lesson can request capture.
$lessonNoTeacher = dzn_ra_lesson($teacher, $student);
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($lessonNoTeacher['lesson_id']), false); dzn_ra_health();
$refused = false;
try { $control->requestRecording($lessonNoTeacher['lesson_id'], 'no-teacher-consent-0001', 1); } catch (RuntimeException $error) { $refused = str_starts_with($error->getMessage(), 'recording_not_authorised:teacher_terms_missing'); }
dzn_ra_assert($refused, 'missing teacher terms must deny capture');
$authority->acceptTeacherTerms($notice[RecordingDecisionAuthorityService::AUDIENCE_TEACHER_TERMS]['uid'], 'en', 'ra-teacher-terms-0001');
$authority->recordTeacherChoice(ConsentPurposeRegistry::TEACHER_RECORDING, 'allow', $notice[RecordingDecisionAuthorityService::AUDIENCE_TEACHER_RECORDING]['uid'], 'en', 'ra-teacher-recording-0001');
$authority->recordTeacherChoice(ConsentPurposeRegistry::TEACHER_RESEARCH, 'opt_in', $notice[RecordingDecisionAuthorityService::AUDIENCE_TEACHER_RESEARCH]['uid'], 'en', 'ra-teacher-research-0001');
// Consent-first policy: missing Student consent denies capture until an affirmative decision.
$missingStudentDenied = false;
try { $control->requestRecording($lessonNoTeacher['lesson_id'], 'no-student-consent-0001', 1); } catch (RuntimeException $error) { $missingStudentDenied = str_starts_with($error->getMessage(), 'recording_not_authorised:student_recording_missing'); }
dzn_ra_assert($missingStudentDenied, 'missing Student recording consent must deny capture');

wp_set_current_user($studentUser);
$authority->recordOwnStudentChoice(ConsentPurposeRegistry::STUDENT_RECORDING, 'allow', $notice[RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RECORDING]['uid'], 'en', 'ra-student-recording-0001');
$authority->recordOwnStudentChoice(ConsentPurposeRegistry::STUDENT_RESEARCH, 'opt_in', $notice[RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RESEARCH]['uid'], 'en', 'ra-student-research-0001');

// A minor requires an active guardian authority grant and affirmative guardian consent.
$minorPolicyVerdict=(new \Delnavazan\Platform\Core\Application\RecordingConsentPolicy())->evaluate(array(
    'lesson_found' => true, 'lesson_canonical' => true, 'lesson_authorised' => true,
    'teacher_terms_current' => true, 'teacher_recording_current' => true,
    'teacher_policy_current' => true, 'student_found' => true,
    'student_capacity' => 'minor', 'guardian_required' => true,
    'guardian_authority_valid' => false, 'guardian_recording_current' => false,
));
dzn_ra_assert(($minorPolicyVerdict['authorised'] ?? true) === false && ($minorPolicyVerdict['reason'] ?? '') === 'guardian_authority_missing', 'a minor without guardian authority must not be recorded');

// Authorised request, immutable evidence and durable start command.
$first = $control->requestRecording($lessonNoTeacher['lesson_id'], 'authorised-request-0001', 1);
dzn_ra_assert($first['state'] === RecordingLifecycle::RECORDING_REQUESTED && $first['content_version'] === 1, 'authorised request must enter recording_requested');
$recording = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recordings WHERE id=%d", $first['recording_id']));
dzn_ra_assert($recording !== null && (int) $recording->authorisation_evidence_id > 0, 'authorisation evidence must be persisted');
dzn_ra_assert(preg_match('/^[a-f0-9]{64}$/D', (string) $recording->authorisation_digest) === 1, 'authorisation digest must be persisted');
dzn_ra_assert((string) $recording->schedule_version_id === (string) $lessonNoTeacher['schedule_id'], 'exact schedule version must be snapshotted');
$commands = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='start'", $first['recording_id']));
dzn_ra_assert($commands === 1, 'one durable start command must be written');
$events = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d", $first['recording_id']));
dzn_ra_assert($events >= 2, 'authorised/request events must be append-only');
// A fresh WordPress process (new control-plane instance) can claim the durable outbox command.
$claimed = (new RecordingControlPlane())->claimCommands(10);
dzn_ra_assert(count($claimed) >= 1, 'WordPress restart must still expose the pending command');
$claimedType = '';
foreach ($claimed as $envelope) if (($envelope['payload']['command_type'] ?? '') === 'start') $claimedType = 'start';
dzn_ra_assert($claimedType === 'start', 'pending start command must survive a WordPress restart');
$wpdb->update($p . 'recording_commands', array('state' => 'pending', 'lease_token_digest' => null, 'lease_expires_at' => null, 'available_at' => $now), array('recording_id' => $first['recording_id'], 'command_type' => 'start'));
$replay = $control->requestRecording($lessonNoTeacher['lesson_id'], 'authorised-request-0001', 1);
dzn_ra_assert($replay['idempotent'] === true && $replay['recording_id'] === $first['recording_id'], 'duplicate request must replay');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recordings WHERE lesson_id=%d", $lessonNoTeacher['lesson_id'])) === 1, 'duplicate request must not append a recording');

// Command completion acknowledges durable execution by command identity, matching the recorder Worker.
$uid = (string) $recording->uid;
$startKey = (string) $wpdb->get_var($wpdb->prepare("SELECT idempotency_key FROM {$p}recording_commands WHERE recording_id=%d AND command_type='start' LIMIT 1", $first['recording_id']));
$missingKeyFailure = '';
try {
    dzn_ra_event($control, array('event' => 'command_completed', 'recording_uid' => $uid, 'content_version' => 1, 'result_code' => 'completed', 'idempotency_key' => hash('sha256', 'completion-missing-key'), 'source' => 'recorder', 'occurred_at' => gmdate('Y-m-d H:i:s')));
} catch (RuntimeException $error) { $missingKeyFailure = $error->getMessage(); }
dzn_ra_assert($missingKeyFailure === 'recording_command_payload_invalid', 'command completion with no command key must be rejected; got ' . $missingKeyFailure);
$claimedStart = (new RecordingControlPlane())->claimCommands(10);
$leasedStart = false;
foreach ($claimedStart as $envelope) if (($envelope['payload']['idempotency_key'] ?? '') === $startKey) $leasedStart = true;
dzn_ra_assert($leasedStart, 'start command must be claimable before completion');
$completedStart = dzn_ra_completion($control, $uid, $startKey);
dzn_ra_assert(($completedStart['applied'] ?? false) === true, 'command completion before lease expiry must mark the command completed');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}recording_commands WHERE idempotency_key=%s", $startKey)) === 'completed', 'claimed command must be completed by its command identity');
$duplicateStart = dzn_ra_completion($control, $uid, $startKey);
dzn_ra_assert(($duplicateStart['idempotent'] ?? false) === true && ($duplicateStart['applied'] ?? true) === false, 'duplicate command completion must be idempotent');
$wpdb->update($p . 'recording_commands', array('content_version' => 2), array('idempotency_key' => $startKey));
$wrongContentVersionFailure = '';
try { dzn_ra_completion($control, $uid, $startKey); } catch (RuntimeException $error) { $wrongContentVersionFailure = $error->getMessage(); }
dzn_ra_assert($wrongContentVersionFailure === 'recording_command_payload_invalid', 'command completion must bind the command row content version; got ' . $wrongContentVersionFailure);
$wpdb->update($p . 'recording_commands', array('content_version' => 1), array('idempotency_key' => $startKey));
$stopRequeue = $control->requestStop($first['recording_id'], 0, 'completion_requeue');
$stopRequeueRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recording_commands WHERE id=%d", (int) $stopRequeue['command_id']));
$stopRequeueKey = (string) $stopRequeueRow->idempotency_key;
$claimedRequeue = (new RecordingControlPlane())->claimCommands(10);
$leasedRequeue = false;
foreach ($claimedRequeue as $envelope) if (($envelope['payload']['idempotency_key'] ?? '') === $stopRequeueKey) $leasedRequeue = true;
dzn_ra_assert($leasedRequeue, 'stop command must be leased before expiry requeue');
$wpdb->update($p . 'recording_commands', array('lease_expires_at' => '2000-01-01 00:00:00'), array('idempotency_key' => $stopRequeueKey));
\Delnavazan\Platform\Core\Application\Recording\RecordingReconciliationWorker::run();
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}recording_commands WHERE idempotency_key=%s", $stopRequeueKey)) === 'pending', 'expired lease must be requeued to pending');
$completedAfterRequeue = dzn_ra_completion($control, $uid, $stopRequeueKey);
dzn_ra_assert(($completedAfterRequeue['applied'] ?? false) === true, 'command completion after requeue must complete the durably executed command');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}recording_commands WHERE idempotency_key=%s", $stopRequeueKey)) === 'completed', 'requeued command must be completed by command identity');
$stopReassign = $control->requestStop($first['recording_id'], 0, 'completion_release');
$stopReassignRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recording_commands WHERE id=%d", (int) $stopReassign['command_id']));
$stopReassignKey = (string) $stopReassignRow->idempotency_key;
$claimedReassign = (new RecordingControlPlane())->claimCommands(10);
$leasedReassign = false;
foreach ($claimedReassign as $envelope) if (($envelope['payload']['idempotency_key'] ?? '') === $stopReassignKey) $leasedReassign = true;
dzn_ra_assert($leasedReassign, 'second stop command must be leased before expiry requeue');
$wpdb->update($p . 'recording_commands', array('lease_expires_at' => '2000-01-01 00:00:00'), array('idempotency_key' => $stopReassignKey));
\Delnavazan\Platform\Core\Application\Recording\RecordingReconciliationWorker::run();
$wpdb->update($p . 'recording_commands', array('available_at' => gmdate('Y-m-d H:i:s', time() - 1)), array('idempotency_key' => $stopReassignKey));
$reclaimed = (new RecordingControlPlane())->claimCommands(10);
$releasedAgain = false;
foreach ($reclaimed as $envelope) if (($envelope['payload']['idempotency_key'] ?? '') === $stopReassignKey) $releasedAgain = true;
dzn_ra_assert($releasedAgain, 'requeued command must be claimable under a fresh lease');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}recording_commands WHERE idempotency_key=%s", $stopReassignKey)) === 'leased', 're-leased command must be leased again before completion');
$completedAfterReassign = dzn_ra_completion($control, $uid, $stopReassignKey);
dzn_ra_assert(($completedAfterReassign['applied'] ?? false) === true, 'command completion after re-lease must complete by command identity');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}recording_commands WHERE idempotency_key=%s", $stopReassignKey)) === 'completed', 're-leased command must be completed by command identity');

// Disabled cohort and stale readiness fail closed.
$uncohort = dzn_ra_lesson($teacher, $student);
dzn_ra_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}recordings") === 1, 'only the authorised recording exists so far');

// Emergency stop is durable, blocks new capture and queues a stop for active/requested work.
$emergencyLesson = dzn_ra_lesson($teacher, $student);
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($emergencyLesson['lesson_id']), false);
dzn_ra_health();
$emergencyRecording = $control->requestRecording($emergencyLesson['lesson_id'], 'emergency-stop-request-0001', 1);
$engaged = $control->engageEmergencyStop(1, 'classroom_performance');
dzn_ra_assert(($engaged['engaged'] ?? false) === true, 'emergency stop must persist');
dzn_ra_assert(RecordingFeatureFlags::emergencyStop()['engaged'] === true, 'emergency stop must be visible to the capture gate');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='stop'", $emergencyRecording['recording_id'])) >= 1, 'emergency stop must queue a stop command');
$blockedLesson = dzn_ra_lesson($teacher, $student);
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($blockedLesson['lesson_id']), false);
$refused = false;
try { $control->requestRecording($blockedLesson['lesson_id'], 'emergency-blocked-0001', 1); } catch (RuntimeException $error) { $refused = $error->getMessage() === 'recording_capture_disabled'; }
dzn_ra_assert($refused, 'emergency stop must refuse every new capture');
$control->releaseEmergencyStop(1);
dzn_ra_assert(RecordingFeatureFlags::emergencyStop()['engaged'] === false, 'emergency stop must be releasable');
// Restore the cohort used by the following readiness assertions.
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($lessonNoTeacher['lesson_id'], $emergencyLesson['lesson_id']), false);

// A completion callback cannot complete another recording's command.
$emergencyRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recordings WHERE id=%d", $emergencyRecording['recording_id']));
$wrongRecordingRejected = false;
try { dzn_ra_completion($control, (string) $emergencyRow->uid, $startKey); } catch (RuntimeException $error) { $wrongRecordingRejected = $error->getMessage() === 'recording_command_not_found'; }
dzn_ra_assert($wrongRecordingRejected, 'command completion must reject a command belonging to a different recording');

// The normal global switch is separate from the emergency stop and queues stops when disabled.
$globalOff = $control->setGlobalCapture(false, 1, 'runtime_test');
dzn_ra_assert(($globalOff['enabled'] ?? true) === false, 'global capture switch must disable capture');
dzn_ra_assert(RecordingFeatureFlags::captureEnabledForLesson($lessonNoTeacher['lesson_id']) === false, 'disabled global capture must refuse new capture');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='stop'", $emergencyRecording['recording_id'])) >= 1, 'disabling global capture must queue a stop');
$globalOn = $control->setGlobalCapture(true, 1, 'runtime_test');
dzn_ra_assert(($globalOn['enabled'] ?? false) === true, 'global capture switch must re-enable capture');
dzn_ra_assert(RecordingFeatureFlags::captureEnabledForLesson($lessonNoTeacher['lesson_id']) === true, 'enabled global capture must restore the normal gates');
$refused = false;
try { $control->requestRecording($uncohort['lesson_id'], 'uncohort-request-0001', 1); } catch (RuntimeException $error) { $refused = $error->getMessage() === 'recording_capture_disabled'; }
dzn_ra_assert($refused, 'lesson outside the staging cohort must be refused');
update_option(RecordingFeatureFlags::SERVICE_HEALTH_OPTION, array('received_at' => time() - 3600, 'ready' => true), false);
$refused = false;
try { $control->requestRecording($lessonNoTeacher['lesson_id'], 'stale-health-0001', 1); } catch (RuntimeException $error) { $refused = str_starts_with($error->getMessage(), 'recording_not_authorised') || $error->getMessage() === 'recording_service_health_stale'; }
dzn_ra_assert($refused, 'stale recorder health must refuse readiness');
dzn_ra_health();

$uid = (string) $recording->uid; $sha = hash('sha256', 'recording-media-' . $uid); $bytes = 17202;
// Out-of-order completion must not skip required states.
$earlyCompletionFailure = '';
try { dzn_ra_event($control, array('event' => 'egress_completed', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'early-complete'), 'source' => 'recorder')); } catch (RuntimeException $error) { $earlyCompletionFailure = $error->getMessage(); }
dzn_ra_assert($earlyCompletionFailure === 'recording_transition_deferred:out_of_order', 'early completion must remain retryable as out-of-order evidence; got ' . $earlyCompletionFailure);
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === RecordingLifecycle::RECORDING_REQUESTED, 'out-of-order event must not advance state');
$started = dzn_ra_event($control, array('event' => 'egress_started', 'recording_uid' => $uid, 'content_version' => 1, 'provider_egress_id' => 'EG_TEST_1', 'idempotency_key' => hash('sha256', 'egress-start'), 'source' => 'recorder'));
dzn_ra_assert(($started['state'] ?? '') === RecordingLifecycle::RECORDING_ACTIVE, 'egress start must enter recording_active');
$duplicate = dzn_ra_event($control, array('event' => 'egress_started', 'recording_uid' => $uid, 'content_version' => 1, 'provider_egress_id' => 'EG_TEST_1', 'idempotency_key' => hash('sha256', 'egress-start'), 'source' => 'recorder'));
dzn_ra_assert(($duplicate['idempotent'] ?? false) === true, 'duplicate webhook must be idempotent');
dzn_ra_event($control, array('event' => 'egress_completed', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'egress-complete'), 'source' => 'recorder'));
dzn_ra_event($control, dzn_ra_media_payload($uid, hash('sha256', 'media-verified'), $sha, $bytes));
$state = (string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id']));
dzn_ra_assert($state === RecordingLifecycle::RECORDING_VERIFIED, 'media evidence must verify the recording');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT source_bytes FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === $bytes, 'source bytes must be persisted');
$earlyVerifiedFailure = '';
try { dzn_ra_event($control, array('event' => 'transfer_verified', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'transfer-verified'), 'bytes' => $bytes, 'sha256' => $sha, 'source' => 'recorder')); } catch (RuntimeException $error) { $earlyVerifiedFailure = $error->getMessage(); }
dzn_ra_assert($earlyVerifiedFailure === 'recording_transition_deferred:out_of_order', 'transfer verification before transfer start must remain retryable; got ' . $earlyVerifiedFailure);
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === RecordingLifecycle::RECORDING_VERIFIED, 'early transfer verification must not advance state');
$transfer = dzn_ra_event($control, array('event' => 'transfer_started', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'transfer-start'), 'source' => 'recorder'));
dzn_ra_assert(($transfer['state'] ?? '') === RecordingLifecycle::TRANSFERRING, 'transfer start must enter transferring');
dzn_ra_event($control, array('event' => 'transfer_failed', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'transfer-fail-1'), 'failure_class' => 'archive_mount_absent', 'source' => 'recorder'));
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === RecordingLifecycle::TRANSFER_RETRY_PENDING, 'transfer failure must enter retry pending');
dzn_ra_event($control, array('event' => 'transfer_started', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'transfer-start-2'), 'source' => 'recorder'));
$confirmationTime = gmdate('Y-m-d H:i:s');
$confirmation = dzn_ra_signed_confirmation($uid, $bytes, $sha, $confirmationTime);
$archivePayload = array('event' => 'archive_confirmed', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'archive-confirmed'), 'confirmation' => $confirmation, 'source' => 'recorder');
// Archive confirmation before transfer_verified must be deferred and retried, without receipt or deletion side effects.
$deferredFailure = '';
try { dzn_ra_event($control, $archivePayload); } catch (RuntimeException $error) { $deferredFailure = $error->getMessage(); }
dzn_ra_assert($deferredFailure === 'recording_transition_deferred:out_of_order', 'archive confirmation before transfer_verified must remain deferred for retry; got ' . $deferredFailure);
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === RecordingLifecycle::TRANSFERRING, 'deferred archive confirmation must keep transferring state');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_archive_confirmations WHERE recording_id=%d", $first['recording_id'])) === 0, 'deferred archive confirmation must not persist a receipt');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $first['recording_id'])) === 0, 'deferred archive confirmation must not queue deletion');
$deferredEventKey = hash('sha256', 'dzn-recording-event|out-of-order|' . $first['recording_id'] . '|' . hash('sha256', 'archive-confirmed'));
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE idempotency_key=%s", $deferredEventKey)) === 1, 'deferred archive confirmation must retain out-of-order evidence for retry');
dzn_ra_event($control, array('event' => 'transfer_verified', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'transfer-verified'), 'bytes' => $bytes, 'sha256' => $sha, 'source' => 'recorder'));
// Signed timestamps are validated only after signature verification and normalized for storage.
foreach (array('impossible' => '2026-02-30 12:00:00', 'malformed' => 'not-a-timestamp') as $label => $badTime) {
    $badConfirmation = dzn_ra_signed_confirmation($uid, $bytes, $sha, $badTime);
    $failure = '';
    try {
        dzn_ra_event($control, array('event' => 'archive_confirmed', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'archive-bad-' . $label), 'confirmation' => $badConfirmation, 'source' => 'recorder'));
    } catch (RuntimeException $error) { $failure = $error->getMessage(); }
    dzn_ra_assert($failure === 'recording_archive_confirmation_failed', 'archive confirmation with ' . $label . ' timestamp must fail closed; got ' . $failure);
}
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === RecordingLifecycle::ARCHIVE_VERIFICATION, 'invalid archive timestamp must not advance lifecycle state');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_archive_confirmations WHERE recording_id=%d", $first['recording_id'])) === 0, 'invalid archive timestamp must not persist a receipt');
// A failure while enqueuing deletion must roll back the receipt and archive transition.
$trigger = 'dzn_ra_fail_' . bin2hex(random_bytes(4));
dzn_ra_trigger($trigger, "CREATE TRIGGER `{$trigger}` BEFORE INSERT ON {$p}recording_commands FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected deletion enqueue failure'");
$injectedEnqueue = false;
try { dzn_ra_event($control, $archivePayload); } catch (Throwable $error) { $injectedEnqueue = true; } finally { dzn_ra_drop_trigger($trigger); }
dzn_ra_assert($injectedEnqueue, 'injected deletion enqueue failure must abort archive confirmation');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === RecordingLifecycle::ARCHIVE_VERIFICATION, 'rollback after deletion enqueue failure must keep archive_verification');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_archive_confirmations WHERE recording_id=%d", $first['recording_id'])) === 0, 'rollback after deletion enqueue failure must remove the receipt');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $first['recording_id'])) === 0, 'rollback after deletion enqueue failure must remove the deletion command');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE idempotency_key=%s", hash('sha256', 'archive-confirmed'))) === 0, 'rollback after deletion enqueue failure must remove archive event evidence');
// A failure on the deletion_queued transition must roll back the earlier archive transition and receipt too.
$trigger = 'dzn_ra_fail_' . bin2hex(random_bytes(4));
dzn_ra_trigger($trigger, "CREATE TRIGGER `{$trigger}` BEFORE UPDATE ON {$p}recordings FOR EACH ROW BEGIN IF NEW.lifecycle_state = 'vps_deletion_pending' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected deletion transition failure'; END IF; END");
$injectedTransition = false;
try { dzn_ra_event($control, $archivePayload); } catch (Throwable $error) { $injectedTransition = true; } finally { dzn_ra_drop_trigger($trigger); }
dzn_ra_assert($injectedTransition, 'injected transition failure must abort archive confirmation');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === RecordingLifecycle::ARCHIVE_VERIFICATION, 'rollback after transition failure must keep archive_verification');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_archive_confirmations WHERE recording_id=%d", $first['recording_id'])) === 0, 'rollback after transition failure must remove the receipt');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $first['recording_id'])) === 0, 'rollback after transition failure must remove the deletion command');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE idempotency_key=%s", hash('sha256', 'archive-confirmed'))) === 0, 'rollback after transition failure must remove archive event evidence');
// Exact replay now completes all archive/deletion work exactly once.
$archived = dzn_ra_event($control, $archivePayload);
dzn_ra_assert(($archived['state'] ?? '') === RecordingLifecycle::ARCHIVED, 'archive confirmation must enter archived');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_archive_confirmations WHERE recording_id=%d", $first['recording_id'])) === 1, 'confirmation must be persisted exactly once');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT confirmation_time FROM {$p}recording_archive_confirmations WHERE recording_id=%d", $first['recording_id'])) === $confirmationTime, 'valid UTC archive confirmation time must be stored normalized');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $first['recording_id'])) === 1, 'exactly one deletion command must be queued after confirmation');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $first['recording_id'])) === 'pending', 'queued deletion command must be pending');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === RecordingLifecycle::VPS_DELETION_PENDING, 'deletion queue must enter vps_deletion_pending');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE idempotency_key=%s", hash('sha256', 'archive-confirmed'))) === 1, 'archive confirmation event must be persisted exactly once');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='deletion_queued'", $first['recording_id'])) === 1, 'deletion_queued event must be persisted exactly once');
$archivedReplay = dzn_ra_event($control, $archivePayload);
dzn_ra_assert(($archivedReplay['idempotent'] ?? false) === true && ($archivedReplay['applied'] ?? true) === false, 'exact archive confirmation replay must be idempotent after commit');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_archive_confirmations WHERE recording_id=%d", $first['recording_id'])) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $first['recording_id'])) === 1, 'archive replay must not duplicate receipt or deletion command');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === RecordingLifecycle::VPS_DELETION_PENDING, 'archive replay must preserve the applicable final state');

// Playback is granted to the owning student only after archive and no withdrawal.
dzn_ra_health();
$playback = (new RecordingPlaybackGrantService())->issueForRecording($uid, 'runtime');
dzn_ra_assert($playback['gateway_url'] === 'https://playback.test/', 'gateway URL must be the configured audience endpoint');
$verifiedGrant = RecordingSignature::verify($playback['grant'], DZN_RECORDING_PLAYBACK_SECRET, RecordingPlaybackGrantService::AUDIENCE, time());
dzn_ra_assert($verifiedGrant['payload']['recording_uid'] === $uid && (int) $verifiedGrant['payload']['exp'] - time() <= RecordingPlaybackGrantService::TTL_SECONDS && RecordingPlaybackGrantService::TTL_SECONDS <= 120, 'playback grant must be bounded and recording-bound');
$access = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_playback_access WHERE recording_id=%d AND event_type='allow'", $first['recording_id']));
dzn_ra_assert($access === 1, 'playback allow must be audited');
$otherUser = dzn_ra_user('other'); wp_set_current_user($otherUser);
$refused = false; try { (new RecordingPlaybackGrantService())->issueForRecording($uid, 'runtime'); } catch (RuntimeException $error) { $refused = str_starts_with($error->getMessage(), 'recording_playback_denied'); }
dzn_ra_assert($refused, 'unrelated principal playback must be denied');
wp_set_current_user($teacherUser);
$teacherPlayback = (new RecordingPlaybackGrantService())->issueForRecording($uid, 'runtime');
dzn_ra_assert($teacherPlayback['grant']['payload']['principal_type'] === 'teacher', 'assigned teacher playback must be authorised');
wp_set_current_user($studentUser);
dzn_ra_health(array('archive_available' => false, 'archive_mount_identity' => ''));
$refused = false; try { (new RecordingPlaybackGrantService())->issueForRecording($uid, 'runtime'); } catch (RuntimeException $error) { $refused = str_starts_with($error->getMessage(), 'recording_playback_denied:archive_unavailable'); }
dzn_ra_assert($refused, 'offline archive must deny playback grant');
dzn_ra_health();

// Guardian playback resolves an explicit active student grant and suppresses other-student metadata.
$guardianUser = dzn_ra_user('guardian');
$guardianGrant = dzn_ra_guardian_grant($student, $guardianUser);
wp_set_current_user($guardianUser);
$guardianPlayback = (new RecordingPlaybackGrantService())->issueForRecording($uid, 'runtime');
dzn_ra_assert($guardianPlayback['grant']['payload']['principal_type'] === 'guardian' && (int) $guardianPlayback['grant']['payload']['principal_id'] === $student, 'guardian with active grant must resolve for the recording student');
$guardianDescriptor = (new RecordingPlaybackGrantService())->descriptorForRecording($uid);
dzn_ra_assert(($guardianDescriptor['recording_uid'] ?? '') === $uid && ($guardianDescriptor['available'] ?? false) === true, 'guardian owner must receive the recording descriptor');
$wpdb->update($p . 'student_acceptance_authority_grants', array('effective_until' => gmdate('Y-m-d H:i:s', time() - 60), 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => $guardianGrant));
$expiredDenied = false;
try { (new RecordingPlaybackGrantService())->issueForRecording($uid, 'runtime'); } catch (RuntimeException $error) { $expiredDenied = str_starts_with($error->getMessage(), 'recording_playback_denied'); }
dzn_ra_assert($expiredDenied, 'expired guardian grant must deny playback');
$wpdb->update($p . 'student_acceptance_authority_grants', array('effective_until' => null, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => $guardianGrant));
$otherGuardianStudent = dzn_ra_student('Other Guardian Student', 'adult');
$otherGuardianGrant = dzn_ra_guardian_grant($otherGuardianStudent, $guardianUser);
$guardianPlaybackMultiple = (new RecordingPlaybackGrantService())->issueForRecording($uid, 'runtime');
dzn_ra_assert($guardianPlaybackMultiple['grant']['payload']['principal_type'] === 'guardian' && (int) $guardianPlaybackMultiple['grant']['payload']['principal_id'] === $student, 'guardian with multiple active student grants must resolve the exact recording student');
$wpdb->update($p . 'student_acceptance_authority_grants', array('state' => 'revoked', 'active_slot' => null, 'revoked_at' => gmdate('Y-m-d H:i:s'), 'revoked_by' => 1, 'reason_code' => 'synthetic_revocation', 'updated_at' => gmdate('Y-m-d H:i:s'), 'updated_by' => 1), array('id' => $guardianGrant));
$revokedDenied = false;
try { (new RecordingPlaybackGrantService())->issueForRecording($uid, 'runtime'); } catch (RuntimeException $error) { $revokedDenied = str_starts_with($error->getMessage(), 'recording_playback_denied'); }
dzn_ra_assert($revokedDenied, 'revoked guardian grant must deny playback');
$otherStudentDescriptor = (new RecordingPlaybackGrantService())->descriptorForRecording($uid);
dzn_ra_assert(($otherStudentDescriptor['recording_uid'] ?? 'x') === '' && ($otherStudentDescriptor['available'] ?? true) === false, 'guardian grant for another student must expose no recording metadata');
wp_set_current_user($studentUser);
unset($otherGuardianGrant);

// WordPress independently authorises deletion before the recorder may unlink the source.
$deletionRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $uid, 'content_version' => 1, 'destination_sha256' => $sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => 0, 'operation' => 'authorize'), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$deletionResponse = RecordingSignature::verify($control->deletionAuthorisation($deletionRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($deletionResponse['payload']['authorised'] ?? false) === true && ($deletionResponse['payload']['delete_archive'] ?? true) === false && (int) ($deletionResponse['payload']['legal_hold_generation'] ?? -1) === 0, 'archived confirmation must authorise source cleanup with exact scope and hold generation');
$badDeletionRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $uid, 'content_version' => 1, 'destination_sha256' => hash('sha256', 'other'), 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => 0, 'operation' => 'authorize'), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$badDeletionResponse = RecordingSignature::verify($control->deletionAuthorisation($badDeletionRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($badDeletionResponse['payload']['authorised'] ?? true) === false, 'digest mismatch must refuse deletion authorisation');
$archiveScopeRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $uid, 'content_version' => 1, 'destination_sha256' => $sha, 'delete_archive' => true, 'legal_hold_state' => 'none', 'legal_hold_generation' => 0, 'operation' => 'authorize'), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$archiveScopeResponse = RecordingSignature::verify($control->deletionAuthorisation($archiveScopeRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($archiveScopeResponse['payload']['authorised'] ?? true) === false && ($archiveScopeResponse['payload']['reason'] ?? '') === 'archive_deletion_not_required', 'archive destruction must require a withdrawal deletion state');

// Legal hold prevents source deletion until released; every transition has its own evidence and reconcile work.
$deletionCommandRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion' ORDER BY id DESC LIMIT 1", $first['recording_id']));
$deletionCommandKey = (string) $deletionCommandRow->idempotency_key;
$hold1 = $control->setLegalHold($first['recording_id'], true, 1, 'legal_review');
dzn_ra_assert(($hold1['legal_hold_state'] ?? '') === 'active' && ($hold1['idempotent'] ?? true) === false, 'first legal hold must apply a new active transition');
$holdReplay = $control->setLegalHold($first['recording_id'], true, 1, 'legal_review');
dzn_ra_assert(($holdReplay['idempotent'] ?? false) === true && ($holdReplay['legal_hold_state'] ?? '') === 'active', 'same-state legal hold replay in the same second must be idempotent');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='legal_hold_applied'", $first['recording_id'])) === 1, 'same-state hold replay must not append a second applied event');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}recording_commands WHERE idempotency_key=%s", $deletionCommandKey)) === 'cancelled', 'legal hold must cancel the pending deletion command');
$cancelledCompletion = dzn_ra_completion($control, $uid, $deletionCommandKey);
dzn_ra_assert(($cancelledCompletion['reason'] ?? '') === 'command_cancelled' && ($cancelledCompletion['applied'] ?? true) === false, 'late completion for cancelled work must be ignored');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}recording_commands WHERE idempotency_key=%s", $deletionCommandKey)) === 'cancelled', 'late completion must not resurrect cancelled work');
$heldDeletion = RecordingSignature::verify($control->deletionAuthorisation($deletionRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($heldDeletion['payload']['authorised'] ?? true) === false && ($heldDeletion['payload']['reason'] ?? '') === 'legal_hold_active', 'legal hold must refuse deletion authorisation');
$refused = false;
try { dzn_ra_event($control, array('event' => 'source_deleted', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'source-deleted-held'), 'deleted_source_bytes' => $bytes, 'deleted_source_sha256' => $sha, 'source' => 'recorder')); } catch (RuntimeException $error) { $refused = $error->getMessage() === 'recording_legal_hold_active'; }
dzn_ra_assert($refused, 'legal hold must refuse source deletion');
// A failed confirmation read during release must roll back the hold-state update and not report success.
$confirmationsTable = $p . 'recording_archive_confirmations';
$confirmationsBackup = $p . 'recording_archive_confirmations_bak_' . bin2hex(random_bytes(3));
if ($wpdb->query("RENAME TABLE {$confirmationsTable} TO {$confirmationsBackup}") === false) throw new RuntimeException('confirmation backup fixture: ' . $wpdb->last_error);
$readFailed = false;
try { $control->setLegalHold($first['recording_id'], false, 1, 'legal_release_failed'); } catch (RuntimeException $error) { $readFailed = true; } finally {
    if ($wpdb->query("RENAME TABLE {$confirmationsBackup} TO {$confirmationsTable}") === false) throw new RuntimeException('confirmation restore fixture: ' . $wpdb->last_error);
}
dzn_ra_assert($readFailed, 'a failed archive-confirmation read must fail legal-hold release');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT legal_hold_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === 'active', 'failed confirmation read must roll back the legal-hold update');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='legal_hold_released'", $first['recording_id'])) === 0, 'failed confirmation read must not append release evidence');
$hold2 = $control->setLegalHold($first['recording_id'], false, 1, 'legal_release');
dzn_ra_assert(($hold2['legal_hold_state'] ?? '') === 'none' && ($hold2['idempotent'] ?? true) === false, 'first legal release must apply a new none transition');
$pendingAfterRelease = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion' AND state='pending'", $first['recording_id']));
dzn_ra_assert($pendingAfterRelease === 1, 'legal release must queue one fresh pending deletion command after confirmation');
// A failure inside the legal-hold transaction must roll back state, event, cancellation and reconciliation.
$trigger = 'dzn_ra_fail_' . bin2hex(random_bytes(4));
dzn_ra_trigger($trigger, "CREATE TRIGGER `{$trigger}` BEFORE INSERT ON {$p}recording_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected legal hold transaction failure'");
$holdTransactionFailed = false;
try { $control->setLegalHold($first['recording_id'], true, 1, 'legal_review_2'); } catch (RuntimeException $error) { $holdTransactionFailed = true; } finally { dzn_ra_drop_trigger($trigger); }
dzn_ra_assert($holdTransactionFailed, 'injected legal-hold event failure must abort the hold transaction');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT legal_hold_state FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === 'none', 'failed hold transaction must roll back the hold state');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion' AND state='pending'", $first['recording_id'])) === 1, 'failed hold transaction must preserve the pending release deletion command');
$hold3 = $control->setLegalHold($first['recording_id'], true, 1, 'legal_review_2');
dzn_ra_assert(($hold3['legal_hold_state'] ?? '') === 'active' && ($hold3['idempotent'] ?? true) === false, 'second legal-hold cycle must apply a new active transition');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='legal_hold_applied'", $first['recording_id'])) === 2, 'second hold cycle must append a distinct applied event');
$hold4 = $control->setLegalHold($first['recording_id'], false, 1, 'legal_release_2');
dzn_ra_assert(($hold4['legal_hold_state'] ?? '') === 'none' && ($hold4['idempotent'] ?? true) === false, 'second legal release must apply a new none transition');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='legal_hold_released'", $first['recording_id'])) === 2, 'second release cycle must append a distinct released event');
$reconcileRows = (array) $wpdb->get_results($wpdb->prepare("SELECT idempotency_key,payload_json FROM {$p}recording_commands WHERE recording_id=%d AND command_type='reconcile' AND payload_json LIKE %s ORDER BY id", $first['recording_id'], '%legal_hold_state%'));
$reconcileStates = array(); $reconcileKeys = array(); $reconcileVersions = array();
foreach ($reconcileRows as $row) { $payload = json_decode((string) $row->payload_json, true); $reconcileStates[] = (string) ($payload['legal_hold_state'] ?? ''); $reconcileVersions[] = (int) ($payload['recording_version'] ?? 0); $reconcileKeys[] = (string) $row->idempotency_key; }
dzn_ra_assert($reconcileStates === array('active', 'none', 'active', 'none'), 'each distinct legal-hold transition must publish its own reconcile command');
dzn_ra_assert(count(array_unique($reconcileKeys)) === 4 && count(array_unique($reconcileVersions)) === 4, 'legal-hold reconcile keys and transition versions must be unique');
$sourceDeletionRows = (array) $wpdb->get_results($wpdb->prepare("SELECT idempotency_key,state FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion' ORDER BY id", $first['recording_id']));
dzn_ra_assert(count($sourceDeletionRows) === 3 && count(array_unique(array_map(static fn($row) => (string) $row->idempotency_key, $sourceDeletionRows))) === 3, 'each release after hold/cancellation must queue a distinct deletion command');
$sourceDeletionStates = array_map(static fn($row) => (string) $row->state, $sourceDeletionRows);
sort($sourceDeletionStates);
dzn_ra_assert($sourceDeletionStates === array('cancelled', 'cancelled', 'pending'), 'final legal release must leave one effective pending deletion command');
$staleHoldRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $uid, 'content_version' => 1, 'destination_sha256' => $sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => 0, 'operation' => 'authorize'), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$staleHoldResponse = RecordingSignature::verify($control->deletionAuthorisation($staleHoldRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($staleHoldResponse['payload']['authorised'] ?? true) === false && ($staleHoldResponse['payload']['reason'] ?? '') === 'legal_hold_state_mismatch', 'deletion authorisation must bind the current legal-hold generation');
$currentHoldRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $uid, 'content_version' => 1, 'destination_sha256' => $sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => (int) $hold4['version'], 'operation' => 'authorize'), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$currentHoldResponse = RecordingSignature::verify($control->deletionAuthorisation($currentHoldRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($currentHoldResponse['payload']['authorised'] ?? false) === true && (int) ($currentHoldResponse['payload']['legal_hold_generation'] ?? -1) === (int) $hold4['version'], 'current legal-hold generation must authorise source cleanup');
$deleted = dzn_ra_event($control, array('event' => 'source_deleted', 'recording_uid' => $uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'source-deleted'), 'deleted_source_bytes' => $bytes, 'deleted_source_sha256' => $sha, 'source' => 'recorder'));
dzn_ra_assert(($deleted['state'] ?? '') === RecordingLifecycle::ARCHIVED_VPS_DELETED, 'verified deletion must enter archived_vps_deleted');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT authoritative_location FROM {$p}recordings WHERE id=%d", $first['recording_id'])) === 'mbox', 'authoritative location must become the Pi archive');

// A valid Unix timestamp in a signed archive confirmation is normalized for DATETIME storage.
$emergencyRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recordings WHERE id=%d", $emergencyRecording['recording_id']));
$emergencyUid = (string) $emergencyRow->uid;
$emergencySha = hash('sha256', 'recording-unix-stamp-' . $emergencyUid);
$emergencyBytes = 17202;
dzn_ra_event($control, array('event' => 'egress_started', 'recording_uid' => $emergencyUid, 'content_version' => 1, 'provider_egress_id' => 'EG_EMERGENCY_UNIX', 'idempotency_key' => hash('sha256', 'emergency-egress-start'), 'source' => 'recorder'));
dzn_ra_event($control, array('event' => 'egress_completed', 'recording_uid' => $emergencyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'emergency-egress-complete'), 'source' => 'recorder'));
dzn_ra_event($control, dzn_ra_media_payload($emergencyUid, hash('sha256', 'emergency-media-verified'), $emergencySha, $emergencyBytes));
dzn_ra_event($control, array('event' => 'transfer_started', 'recording_uid' => $emergencyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'emergency-transfer-start'), 'source' => 'recorder'));
dzn_ra_event($control, array('event' => 'transfer_verified', 'recording_uid' => $emergencyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'emergency-transfer-verified'), 'bytes' => $emergencyBytes, 'sha256' => $emergencySha, 'source' => 'recorder'));
$unixTime = 1700000000;
$emergencyConfirmation = dzn_ra_signed_confirmation($emergencyUid, $emergencyBytes, $emergencySha, $unixTime);
$emergencyArchivePayload = array('event' => 'archive_confirmed', 'recording_uid' => $emergencyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'emergency-archive-confirmed'), 'confirmation' => $emergencyConfirmation, 'source' => 'recorder');
// Hold before confirmation: archive receipt is durable but deletion work is withheld until release.
$emergencyHold = $control->setLegalHold($emergencyRecording['recording_id'], true, 1, 'hold_before_archive');
dzn_ra_assert(($emergencyHold['legal_hold_state'] ?? '') === 'active' && ($emergencyHold['idempotent'] ?? true) === false, 'hold before archive must apply');
$emergencyArchived = dzn_ra_event($control, $emergencyArchivePayload);
dzn_ra_assert(($emergencyArchived['state'] ?? '') === RecordingLifecycle::ARCHIVED, 'Unix-timestamp archive confirmation must archive');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT confirmation_time FROM {$p}recording_archive_confirmations WHERE recording_id=%d", $emergencyRecording['recording_id'])) === gmdate('Y-m-d H:i:s', $unixTime), 'Unix archive confirmation timestamp must be normalized for storage');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $emergencyRecording['recording_id'])) === RecordingLifecycle::ARCHIVED, 'held archive confirmation must remain archived without queuing deletion');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $emergencyRecording['recording_id'])) === 0, 'held archive confirmation must not enqueue deletion');
$emergencyHeldReplay = dzn_ra_event($control, $emergencyArchivePayload);
dzn_ra_assert(($emergencyHeldReplay['idempotent'] ?? false) === true && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $emergencyRecording['recording_id'])) === 0, 'held archive replay must not queue deletion');
$emergencyRelease = $control->setLegalHold($emergencyRecording['recording_id'], false, 1, 'release_after_archive');
dzn_ra_assert(($emergencyRelease['legal_hold_state'] ?? '') === 'none' && ($emergencyRelease['idempotent'] ?? true) === false, 'release after held archive must apply');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $emergencyRecording['recording_id'])) === RecordingLifecycle::VPS_DELETION_PENDING, 'release after held archive must queue deletion and enter vps_deletion_pending');
$emergencyDeletionRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion' ORDER BY id DESC LIMIT 1", $emergencyRecording['recording_id']));
$emergencyDeletionPayload = json_decode((string) $emergencyDeletionRow->payload_json, true);
dzn_ra_assert(($emergencyDeletionRow->state ?? '') === 'pending' && ($emergencyDeletionPayload['legal_hold_state'] ?? '') === 'none' && (int) ($emergencyDeletionPayload['recording_version'] ?? 0) === (int) $emergencyRelease['version'], 'release deletion command must be pending and carry the release transition version');
$archiveWithdraw = $control->withdrawRecording($emergencyRecording['recording_id'], 1, 'direct_archive_withdrawal');
dzn_ra_assert(($archiveWithdraw['state'] ?? '') === RecordingLifecycle::DELETION_REQUIRED, 'direct withdrawal of archived recording must require deletion');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='withdrawal_disposition' AND state='pending'", $emergencyRecording['recording_id'])) === 1, 'direct withdrawal of archived recording must queue the archive disposition command');
$archiveWithdrawReplay = $control->withdrawRecording($emergencyRecording['recording_id'], 1, 'direct_archive_withdrawal');
dzn_ra_assert(($archiveWithdrawReplay['idempotent'] ?? false) === true && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='withdrawal_disposition'", $emergencyRecording['recording_id'])) === 1, 'archive withdrawal replay must be idempotent');
$archiveWithdrawArchiveReplay = dzn_ra_event($control, $emergencyArchivePayload);
dzn_ra_assert(($archiveWithdrawArchiveReplay['idempotent'] ?? false) === true && ($archiveWithdrawArchiveReplay['state'] ?? '') === RecordingLifecycle::DELETION_REQUIRED, 'exact archive callback replay after withdrawal must be idempotent without restarting deletion');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $emergencyRecording['recording_id'])) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='withdrawal_disposition'", $emergencyRecording['recording_id'])) === 1, 'post-withdrawal archive replay must not add commands');
$withdrawalArchiveRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $emergencyUid, 'content_version' => 1, 'destination_sha256' => $emergencySha, 'delete_archive' => true, 'legal_hold_state' => 'none', 'legal_hold_generation' => (int) $emergencyRelease['version'], 'operation' => 'authorize'), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$withdrawalArchiveResponse = RecordingSignature::verify($control->deletionAuthorisation($withdrawalArchiveRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($withdrawalArchiveResponse['payload']['authorised'] ?? false) === true && ($withdrawalArchiveResponse['payload']['delete_archive'] ?? false) === true, 'withdrawal deletion state must authorise archive destruction scope');
// Receipt order A: source-only cleanup during deletion_required must not discharge withdrawal or clear archive authority.
$emergencySourceOnlyPayload = array('event' => 'source_deleted', 'recording_uid' => $emergencyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'emergency-source-only-receipt'), 'deleted_source_bytes' => $emergencyBytes, 'deleted_source_sha256' => $emergencySha, 'archive_deleted' => false, 'source' => 'recorder');
$emergencySourceOnlyReceipt = dzn_ra_event($control, $emergencySourceOnlyPayload);
dzn_ra_assert(($emergencySourceOnlyReceipt['applied'] ?? false) === true && ($emergencySourceOnlyReceipt['state'] ?? '') === RecordingLifecycle::DELETION_REQUIRED, 'source-only cleanup during withdrawal must remain deletion_required');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $emergencyRecording['recording_id'])) === RecordingLifecycle::DELETION_REQUIRED && (string) $wpdb->get_var($wpdb->prepare("SELECT vps_deleted_at FROM {$p}recordings WHERE id=%d", $emergencyRecording['recording_id'])) !== '', 'source-only cleanup must record vps deletion evidence without discharging archive withdrawal');
$emergencySourceOnlyReplay = dzn_ra_event($control, $emergencySourceOnlyPayload);
dzn_ra_assert(($emergencySourceOnlyReplay['idempotent'] ?? false) === true, 'source-only deletion receipt replay must be idempotent');
$emergencyArchiveDeletedPayload = array('event' => 'source_deleted', 'recording_uid' => $emergencyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'emergency-archive-deleted-receipt'), 'deleted_source_bytes' => $emergencyBytes, 'deleted_source_sha256' => $emergencySha, 'archive_deleted' => true, 'source' => 'recorder');
$emergencyArchiveDeletedReceipt = dzn_ra_event($control, $emergencyArchiveDeletedPayload);
dzn_ra_assert(($emergencyArchiveDeletedReceipt['state'] ?? '') === RecordingLifecycle::ARCHIVED_VPS_DELETED, 'later archive deletion receipt must complete withdrawal');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT authoritative_location FROM {$p}recordings WHERE id=%d", $emergencyRecording['recording_id'])) === 'none', 'archive deletion receipt must clear authoritative location');

// Base-format ARCHIVED recovery: legacy projected event digest is recognised only with the exact matching signed receipt.
$legacyLesson = dzn_ra_lesson($teacher, $student);
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($legacyLesson['lesson_id']), false);
dzn_ra_health();
$legacyRequest = $control->requestRecording($legacyLesson['lesson_id'], 'legacy-archive-request-0001', 1);
$legacyRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recordings WHERE id=%d", $legacyRequest['recording_id']));
$legacyUid = (string) $legacyRow->uid;
$legacySha = hash('sha256', 'legacy-archive-media-' . $legacyUid);
$legacyBytes = 17202;
dzn_ra_event($control, array('event' => 'egress_started', 'recording_uid' => $legacyUid, 'content_version' => 1, 'provider_egress_id' => 'EG_LEGACY_ARCHIVE', 'idempotency_key' => hash('sha256', 'legacy-egress-start'), 'source' => 'recorder'));
dzn_ra_event($control, array('event' => 'egress_completed', 'recording_uid' => $legacyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'legacy-egress-complete'), 'source' => 'recorder'));
dzn_ra_event($control, dzn_ra_media_payload($legacyUid, hash('sha256', 'legacy-media-verified'), $legacySha, $legacyBytes));
dzn_ra_event($control, array('event' => 'transfer_started', 'recording_uid' => $legacyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'legacy-transfer-start'), 'source' => 'recorder'));
dzn_ra_event($control, array('event' => 'transfer_verified', 'recording_uid' => $legacyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'legacy-transfer-verified'), 'bytes' => $legacyBytes, 'sha256' => $legacySha, 'source' => 'recorder'));
$legacyCurrent = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recordings WHERE id=%d", $legacyRow->id));
$legacyConfirmationTime = gmdate('Y-m-d H:i:s');
$legacyConfirmation = dzn_ra_signed_confirmation($legacyUid, $legacyBytes, $legacySha, $legacyConfirmationTime);
$legacyIdem = hash('sha256', 'legacy-archive-confirmed');
$legacyEvidence = array('destination_object_key' => (string) $legacyConfirmation['destination_object_key']);
$legacyDigest = RecordingSignature::payloadDigest($legacyEvidence);
$legacyNow = gmdate('Y-m-d H:i:s');
$legacyReceiptInserted = $wpdb->insert($p . 'recording_archive_confirmations', array(
    'uid' => Identifier::uid(), 'recording_id' => (int) $legacyRow->id, 'content_version' => 1,
    'source_bytes' => $legacyBytes, 'destination_bytes' => $legacyBytes,
    'source_sha256' => $legacySha, 'destination_sha256' => $legacySha,
    'archive_node_identity' => 'mbox-test-node', 'destination_object_key' => (string) $legacyConfirmation['destination_object_key'],
    'durable_commit_receipt' => (string) $legacyConfirmation['durable_commit_receipt'],
    'confirmation_signature' => (string) $legacyConfirmation['confirmation_signature'],
    'confirmation_time' => $legacyConfirmationTime, 'received_at' => $legacyNow, 'created_at' => $legacyNow,
));
dzn_ra_assert($legacyReceiptInserted !== false, 'legacy receipt fixture failed: ' . $wpdb->last_error);
$legacyReceiptId = (int) $wpdb->insert_id;
$legacyEventInserted = $wpdb->insert($p . 'recording_events', array(
    'uid' => Identifier::uid(), 'recording_id' => (int) $legacyRow->id, 'content_version' => 1,
    'event_type' => 'archive_confirmed', 'expected_state' => RecordingLifecycle::ARCHIVE_VERIFICATION, 'resulting_state' => RecordingLifecycle::ARCHIVED,
    'idempotency_key' => $legacyIdem, 'payload_digest' => $legacyDigest, 'actor_type' => 'system', 'actor_id' => null,
    'source' => 'recorder', 'reason_code' => 'archive_confirmed', 'evidence_json' => RecordingSignature::canonicalJson($legacyEvidence),
    'occurred_at' => $legacyNow, 'received_at' => $legacyNow, 'created_at' => $legacyNow,
));
dzn_ra_assert($legacyEventInserted !== false, 'legacy event fixture failed: ' . $wpdb->last_error);
$legacyUpdated = $wpdb->update($p . 'recordings', array('lifecycle_state' => RecordingLifecycle::ARCHIVED, 'version' => (int) $legacyCurrent->version + 1, 'archived_at' => $legacyNow, 'authoritative_location' => 'mbox', 'archive_object_key' => (string) $legacyConfirmation['destination_object_key'], 'archive_node_identity' => 'mbox-test-node', 'updated_at' => $legacyNow), array('id' => (int) $legacyRow->id, 'version' => (int) $legacyCurrent->version));
dzn_ra_assert($legacyUpdated === 1, 'legacy state fixture failed');
$legacyArchivePayload = array('event' => 'archive_confirmed', 'recording_uid' => $legacyUid, 'content_version' => 1, 'idempotency_key' => $legacyIdem, 'confirmation' => $legacyConfirmation, 'source' => 'recorder');
$legacyObjectKey = (string) $legacyConfirmation['destination_object_key'];
$wpdb->update($p . 'recording_archive_confirmations', array('destination_object_key' => 'wrong-archive-object-key'), array('id' => $legacyReceiptId));
$legacyConflictFailure = '';
try { dzn_ra_event($control, $legacyArchivePayload); } catch (RuntimeException $error) { $legacyConflictFailure = $error->getMessage(); }
dzn_ra_assert($legacyConflictFailure === 'recording_idempotency_conflict', 'archived legacy receipt with conflicting object key must be refused');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $legacyRow->id)) === 0, 'conflicting legacy receipt must not queue deletion');
$wpdb->update($p . 'recording_archive_confirmations', array('destination_object_key' => $legacyObjectKey), array('id' => $legacyReceiptId));
$wpdb->update($p . 'recording_archive_confirmations', array('archive_node_identity' => 'wrong-archive-node'), array('id' => $legacyReceiptId));
$legacyConflictFailure = '';
try { dzn_ra_event($control, $legacyArchivePayload); } catch (RuntimeException $error) { $legacyConflictFailure = $error->getMessage(); }
dzn_ra_assert($legacyConflictFailure === 'recording_idempotency_conflict', 'archived legacy receipt with conflicting archive node must be refused');
$wpdb->update($p . 'recording_archive_confirmations', array('archive_node_identity' => 'mbox-test-node'), array('id' => $legacyReceiptId));
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $legacyRow->id)) === 0, 'conflicting legacy receipt must not queue deletion');
$legacyCommandKey = hash('sha256', 'dzn-recording-command|source-deletion|' . (int) $legacyRow->id . '|1');
$legacyCommandPayload = array('recording_uid' => $legacyUid, 'content_version' => 1, 'expected_source_bytes' => $legacyBytes, 'expected_source_sha256' => $legacySha, 'archive_object_key' => $legacyObjectKey, 'archive_node_identity' => 'mbox-test-node');
$legacyCommandInserted = $wpdb->insert($p . 'recording_commands', array(
    'uid' => Identifier::uid(), 'recording_id' => (int) $legacyRow->id, 'content_version' => 1, 'command_type' => 'source_deletion',
    'idempotency_key' => $legacyCommandKey, 'payload_digest' => RecordingSignature::payloadDigest($legacyCommandPayload),
    'payload_json' => RecordingSignature::canonicalJson($legacyCommandPayload), 'expected_state' => RecordingLifecycle::ARCHIVED,
    'state' => 'pending', 'attempts' => 0, 'max_attempts' => 8, 'available_at' => $legacyNow, 'created_at' => $legacyNow, 'updated_at' => $legacyNow, 'version' => 1,
));
dzn_ra_assert($legacyCommandInserted !== false, 'legacy command fixture failed: ' . $wpdb->last_error);
$legacyRecovered = dzn_ra_event($control, $legacyArchivePayload);
dzn_ra_assert(($legacyRecovered['idempotent'] ?? false) === true && ($legacyRecovered['state'] ?? '') === RecordingLifecycle::VPS_DELETION_PENDING, 'matching legacy receipt must recover archived deletion work');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $legacyRow->id)) === RecordingLifecycle::VPS_DELETION_PENDING, 'legacy recovery must enter vps_deletion_pending');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion' AND state='pending'", $legacyRow->id)) === 1, 'legacy recovery must queue exactly one pending deletion command');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT idempotency_key FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion' LIMIT 1", $legacyRow->id)) === $legacyCommandKey, 'legacy recovery must reuse the applicable already-enqueued deletion command identity');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE idempotency_key=%s", $legacyIdem)) === 1 && (string) $wpdb->get_var($wpdb->prepare("SELECT payload_digest FROM {$p}recording_events WHERE idempotency_key=%s", $legacyIdem)) === $legacyDigest, 'legacy event evidence must remain immutable after recovery');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='deletion_queued'", $legacyRow->id)) === 1, 'legacy recovery must apply deletion_queued once');
$legacyReplay = dzn_ra_event($control, $legacyArchivePayload);
dzn_ra_assert(($legacyReplay['idempotent'] ?? false) === true && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", $legacyRow->id)) === 1, 'legacy recovery replay must not duplicate deletion work');
// Receipt order B: archive deletion first must not be undone by a delayed source-only receipt.
$legacyWithdraw = $control->withdrawRecording((int) $legacyRow->id, 1, 'legacy_receipt_order');
dzn_ra_assert(($legacyWithdraw['state'] ?? '') === RecordingLifecycle::DELETION_REQUIRED, 'legacy withdrawal must enter deletion_required');
$legacyArchiveReceipt = dzn_ra_event($control, array('event' => 'source_deleted', 'recording_uid' => $legacyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'legacy-archive-deleted-receipt'), 'deleted_source_bytes' => $legacyBytes, 'deleted_source_sha256' => $legacySha, 'archive_deleted' => true, 'source' => 'recorder'));
dzn_ra_assert(($legacyArchiveReceipt['state'] ?? '') === RecordingLifecycle::ARCHIVED_VPS_DELETED && (string) $wpdb->get_var($wpdb->prepare("SELECT authoritative_location FROM {$p}recordings WHERE id=%d", $legacyRow->id)) === 'none', 'archive deletion receipt must enter terminal deletion state with no authoritative location');
$legacyDelayedSource = dzn_ra_event($control, array('event' => 'source_deleted', 'recording_uid' => $legacyUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'legacy-delayed-source-receipt'), 'deleted_source_bytes' => $legacyBytes, 'deleted_source_sha256' => $legacySha, 'archive_deleted' => false, 'source' => 'recorder'));
dzn_ra_assert(($legacyDelayedSource['state'] ?? '') === RecordingLifecycle::ARCHIVED_VPS_DELETED && (string) $wpdb->get_var($wpdb->prepare("SELECT authoritative_location FROM {$p}recordings WHERE id=%d", $legacyRow->id)) === 'none', 'delayed source-only receipt must not restore mbox after archive deletion');

// Archive confirmation validates source identity against the locked recording row, not a stale pre-lock view.
$lockIdentityLesson = dzn_ra_lesson($teacher, $student);
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($lockIdentityLesson['lesson_id']), false);
dzn_ra_health();
$lockIdentityRequest = $control->requestRecording($lockIdentityLesson['lesson_id'], 'locked-source-identity-0001', 1);
$lockIdentityRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recordings WHERE id=%d", $lockIdentityRequest['recording_id']));
$lockIdentityUid = (string) $lockIdentityRow->uid;
$lockIdentitySha = hash('sha256', 'locked-identity-media-' . $lockIdentityUid);
$lockIdentityBytes = 17202;
$lockIdentityWrongSha = hash('sha256', 'stale-before-lock-' . $lockIdentityUid);
dzn_ra_event($control, array('event' => 'egress_started', 'recording_uid' => $lockIdentityUid, 'content_version' => 1, 'provider_egress_id' => 'EG_LOCK_IDENTITY', 'idempotency_key' => hash('sha256', 'locked-identity-start'), 'source' => 'recorder'));
dzn_ra_event($control, array('event' => 'egress_completed', 'recording_uid' => $lockIdentityUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'locked-identity-complete'), 'source' => 'recorder'));
dzn_ra_event($control, dzn_ra_media_payload($lockIdentityUid, hash('sha256', 'locked-identity-media'), $lockIdentitySha, $lockIdentityBytes));
dzn_ra_event($control, array('event' => 'transfer_started', 'recording_uid' => $lockIdentityUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'locked-identity-transfer-start'), 'source' => 'recorder'));
dzn_ra_event($control, array('event' => 'transfer_verified', 'recording_uid' => $lockIdentityUid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'locked-identity-transfer-verified'), 'bytes' => $lockIdentityBytes, 'sha256' => $lockIdentitySha, 'source' => 'recorder'));
$lockIdentityConfirmation = dzn_ra_signed_confirmation($lockIdentityUid, $lockIdentityBytes, $lockIdentityWrongSha, gmdate('Y-m-d H:i:s'));
$lockIdentityIdempotency = hash('sha256', 'locked-identity-archive-confirmed');
$lockIdentityPayload = array('event' => 'archive_confirmed', 'recording_uid' => $lockIdentityUid, 'content_version' => 1, 'idempotency_key' => $lockIdentityIdempotency, 'confirmation' => $lockIdentityConfirmation, 'source' => 'recorder');
$staleRecording = clone $lockIdentityRow;
$staleRecording->source_bytes = 0;
$staleRecording->source_sha256 = '';
$confirmArchiveMethod = (new ReflectionClass($control))->getMethod('confirmArchive');
$confirmArchiveMethod->setAccessible(true);
$staleArchiveResult = $confirmArchiveMethod->invoke($control, $staleRecording, $lockIdentityPayload, $lockIdentityIdempotency, RecordingSignature::payloadDigest($lockIdentityPayload), 'recorder');
dzn_ra_assert(($staleArchiveResult['state'] ?? '') === RecordingLifecycle::QUARANTINED, 'locked source identity mismatch must quarantine instead of archiving from a stale view');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", (int) $lockIdentityRow->id)) === RecordingLifecycle::QUARANTINED, 'locked source identity mismatch must persist quarantine');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_archive_confirmations WHERE recording_id=%d", (int) $lockIdentityRow->id)) === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='source_deletion'", (int) $lockIdentityRow->id)) === 0, 'locked source identity mismatch must not store a receipt or queue deletion');

// Direct withdrawal success, replay and enqueue rollback.
$directLesson = dzn_ra_lesson($teacher, $student);
$rollbackLesson = dzn_ra_lesson($teacher, $student);
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($directLesson['lesson_id']), false);
dzn_ra_health();
$directRequest = $control->requestRecording($directLesson['lesson_id'], 'direct-withdrawal-request-0001', 1);
$directWithdraw = $control->withdrawRecording($directRequest['recording_id'], 1, 'direct_withdrawal');
dzn_ra_assert(($directWithdraw['state'] ?? '') === RecordingLifecycle::DELETION_REQUIRED, 'direct withdrawal must apply the lifecycle transition');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='stop' AND state='pending'", $directRequest['recording_id'])) === 1, 'direct withdrawal must queue the stop command');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT disposition_state FROM {$p}recordings WHERE id=%d", $directRequest['recording_id'])) === 'deletion_required', 'direct withdrawal must persist the disposition state');
$directReplay = $control->withdrawRecording($directRequest['recording_id'], 1, 'direct_withdrawal');
dzn_ra_assert(($directReplay['idempotent'] ?? false) === true && ($directReplay['applied'] ?? true) === false, 'direct withdrawal replay must be idempotent');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='withdrawal_stop'", $directRequest['recording_id'])) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='stop'", $directRequest['recording_id'])) === 1, 'direct withdrawal replay must not duplicate evidence or commands');
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($rollbackLesson['lesson_id']), false);
$rollbackRequest = $control->requestRecording($rollbackLesson['lesson_id'], 'direct-withdrawal-rollback-0001', 1);
$trigger = 'dzn_ra_fail_' . bin2hex(random_bytes(4));
dzn_ra_trigger($trigger, "CREATE TRIGGER `{$trigger}` BEFORE INSERT ON {$p}recording_commands FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected withdrawal enqueue failure'");
$withdrawEnqueueFailed = false;
try { $control->withdrawRecording($rollbackRequest['recording_id'], 1, 'direct_withdrawal_rollback'); } catch (RuntimeException $error) { $withdrawEnqueueFailed = true; } finally { dzn_ra_drop_trigger($trigger); }
dzn_ra_assert($withdrawEnqueueFailed, 'injected withdrawal enqueue failure must abort the withdrawal transaction');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", $rollbackRequest['recording_id'])) === RecordingLifecycle::RECORDING_REQUESTED, 'failed withdrawal enqueue must roll back lifecycle state');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT disposition_state FROM {$p}recordings WHERE id=%d", $rollbackRequest['recording_id'])) === 'none', 'failed withdrawal enqueue must roll back disposition state');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='withdrawal_stop'", $rollbackRequest['recording_id'])) === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='stop'", $rollbackRequest['recording_id'])) === 0, 'failed withdrawal enqueue must roll back event and command');
$rollbackWithdraw = $control->withdrawRecording($rollbackRequest['recording_id'], 1, 'direct_withdrawal_rollback');
dzn_ra_assert(($rollbackWithdraw['state'] ?? '') === RecordingLifecycle::DELETION_REQUIRED && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='stop' AND state='pending'", $rollbackRequest['recording_id'])) === 1, 'direct withdrawal must succeed after clearing the enqueue failure');

// A reschedule before capture invalidates; a started recording is never re-bound.
$rescheduleLesson = dzn_ra_lesson($teacher, $student);
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($rescheduleLesson['lesson_id']), false);
$rescheduleRecording = $control->requestRecording($rescheduleLesson['lesson_id'], 'reschedule-request-0001', 1);
$invalidated = RecordingInvalidationListener::invalidateUnstarted($rescheduleLesson['lesson_id'], 'schedule_revise');
dzn_ra_assert(count($invalidated) === 1 && $invalidated[0]['state'] === RecordingLifecycle::FAILED, 'reschedule must invalidate an unstarted recording');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='start' AND state IN ('pending','leased')", $rescheduleRecording['recording_id'])) === 0, 'start command must be cancelled on invalidation');

// Consent-first withdrawal stops active capture, queues disposition and blocks playback/new capture.
$withdrawLesson = dzn_ra_lesson($teacher, $student);
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($withdrawLesson['lesson_id']), false);
$withdrawRecording = $control->requestRecording($withdrawLesson['lesson_id'], 'withdraw-request-0001', 1);
$withdrawRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recordings WHERE id=%d", $withdrawRecording['recording_id']));
dzn_ra_event($control, array('event' => 'egress_started', 'recording_uid' => $withdrawRow->uid, 'content_version' => 1, 'provider_egress_id' => 'EG_WITHDRAW', 'idempotency_key' => hash('sha256', 'withdraw-start'), 'source' => 'recorder'));
wp_set_current_user($studentUser);
$withdrawal = (new ConsentWithdrawalService())->withdrawStudentRecording($notice[RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RECORDING]['uid'], 'en', 'ra-student-withdraw-0001');
dzn_ra_assert($withdrawal['state'] === 'decline', 'withdrawal must append a decline decision');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='stop'", $withdrawRecording['recording_id'])) >= 1, 'a recording withdrawal must queue stop capture');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT disposition_state FROM {$p}recordings WHERE id=%d", $withdrawRecording['recording_id'])) !== 'none', 'a recording withdrawal must update recording disposition');
$deniedPlayback='';
try{(new RecordingPlaybackGrantService())->issueForRecording((string)$recording->uid,'runtime');}catch(\Throwable $error){$deniedPlayback=$error->getMessage();}
dzn_ra_assert(str_starts_with($deniedPlayback,'recording_playback_denied'), 'withdrawal must prevent new playback authorisations for existing recordings');
$deniedLivePlayback='';
try{(new RecordingPlaybackGrantService())->issueForRecording((string)$withdrawRow->uid,'runtime');}catch(\Throwable $error){$deniedLivePlayback=$error->getMessage();}
dzn_ra_assert(str_starts_with($deniedLivePlayback,'recording_playback_denied'), 'a withdrawn active recording must not receive a playback grant');
wp_set_current_user(1);

// A new request after withdrawal is denied until a fresh affirmative consent exists.
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($lessonNoTeacher['lesson_id'], $withdrawLesson['lesson_id']), false);
$afterDeclineDenied = false;
try { $control->requestRecording($lessonNoTeacher['lesson_id'], 'post-withdrawal-0001', 1); } catch (RuntimeException $error) { $afterDeclineDenied = str_starts_with($error->getMessage(), 'recording_not_authorised:student_recording_declined'); }
dzn_ra_assert($afterDeclineDenied, 'a recording decline must block later capture until fresh consent');
// Restore explicit Student consent for the remaining lifecycle/archive scenarios.
wp_set_current_user($studentUser);
$authority->recordOwnStudentChoice(ConsentPurposeRegistry::STUDENT_RECORDING, 'allow', $notice[RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RECORDING]['uid'], 'en', 'ra-student-recording-0002');
wp_set_current_user(1);

// Recording consent without current research consent cannot enter the ML dataset.
wp_set_current_user($studentUser);
(new ConsentWithdrawalService())->withdrawStudentResearch($notice[RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RESEARCH]['uid'], 'en', 'ra-student-research-withdraw-0001');
$ml = new MlDatasetEligibilityService();
$evaluation = $ml->evaluate(array('source_recording_id' => (string) $recording->uid, 'lesson_id' => $lessonNoTeacher['lesson_id'], 'content_digest' => $sha));
dzn_ra_assert(($evaluation['eligible'] ?? true) === false, 'recording consent alone must not make material research-eligible');
dzn_ra_assert(RecordingDecisionAuthorityService::RESEARCH_EXPORT_ENABLED === false, 'research export must remain disabled');

// Cycle-5 verification: two-phase deletion authorization, in-flight hold outcome, archive scope receipt guard,
// terminal withdrawal, legacy released-hold reconciliation, and failed event lookup fail-closed.
$cycle5Lesson = dzn_ra_lesson($teacher, $student);
update_option(RecordingFeatureFlags::STAGING_COHORT_OPTION, array($cycle5Lesson['lesson_id']), false);
dzn_ra_health();
$cycle5Request = $control->requestRecording($cycle5Lesson['lesson_id'], 'cycle5-authz-request-0001', 1);
$cycle5Row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recordings WHERE id=%d", $cycle5Request['recording_id']));
$cycle5Uid = (string) $cycle5Row->uid;
$cycle5Sha = hash('sha256', 'cycle5-media-' . $cycle5Uid);
$cycle5Bytes = 17202;
dzn_ra_event($control, array('event' => 'egress_started', 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'provider_egress_id' => 'EG_CYCLE5', 'idempotency_key' => hash('sha256', 'cycle5-egress-start'), 'source' => 'recorder'));
dzn_ra_event($control, array('event' => 'egress_completed', 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'cycle5-egress-complete'), 'source' => 'recorder'));
dzn_ra_event($control, dzn_ra_media_payload($cycle5Uid, hash('sha256', 'cycle5-media'), $cycle5Sha, $cycle5Bytes));
dzn_ra_event($control, array('event' => 'transfer_started', 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'cycle5-transfer-start'), 'source' => 'recorder'));
dzn_ra_event($control, array('event' => 'transfer_verified', 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'cycle5-transfer-verified'), 'bytes' => $cycle5Bytes, 'sha256' => $cycle5Sha, 'source' => 'recorder'));
$cycle5Confirmation = dzn_ra_signed_confirmation($cycle5Uid, $cycle5Bytes, $cycle5Sha, gmdate('Y-m-d H:i:s'));
dzn_ra_event($control, array('event' => 'archive_confirmed', 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'cycle5-archive-confirmed'), 'confirmation' => $cycle5Confirmation, 'source' => 'recorder'));
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", (int) $cycle5Row->id)) === RecordingLifecycle::VPS_DELETION_PENDING, 'cycle5 fixture must enter vps_deletion_pending');

// Archive destruction receipt is refused while WordPress still expects source-only cleanup.
$outOfScopeFailure = '';
try {
    dzn_ra_event($control, array('event' => 'source_deleted', 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'cycle5-out-of-scope-archive-receipt'), 'deleted_source_bytes' => $cycle5Bytes, 'deleted_source_sha256' => $cycle5Sha, 'archive_deleted' => true, 'source' => 'recorder'));
} catch (RuntimeException $error) { $outOfScopeFailure = $error->getMessage(); }
dzn_ra_assert($outOfScopeFailure === 'recording_transition_refused:archive_deletion_scope_mismatch', 'first-time archive deletion receipt must require withdrawal deletion_required state');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}recordings WHERE id=%d", (int) $cycle5Row->id)) === RecordingLifecycle::VPS_DELETION_PENDING && (string) $wpdb->get_var($wpdb->prepare("SELECT authoritative_location FROM {$p}recordings WHERE id=%d", (int) $cycle5Row->id)) === 'mbox', 'out-of-scope archive receipt must not alter lifecycle or authoritative location');

$cycle5AuthorizeRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'destination_sha256' => $cycle5Sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => 0, 'operation' => 'authorize', 'authorisation_id' => ''), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$cycle5AuthorizeResponse = RecordingSignature::verify($control->deletionAuthorisation($cycle5AuthorizeRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
$cycle5AuthorizePayload = $cycle5AuthorizeResponse['payload'];
dzn_ra_assert(($cycle5AuthorizePayload['authorised'] ?? false) === true && ($cycle5AuthorizePayload['operation'] ?? '') === 'authorize' && preg_match('/^[a-f0-9]{32}$/D', (string) ($cycle5AuthorizePayload['authorisation_id'] ?? '')) === 1 && (int) ($cycle5AuthorizePayload['permit_expires_at'] ?? 0) > time(), 'authorize must issue a bound short-lived deletion permit');
$cycle5PermitOne = (string) $cycle5AuthorizePayload['authorisation_id'];
$cycle5HoldOne = $control->setLegalHold((int) $cycle5Row->id, true, 1, 'cycle5_hold_after_authorize');
dzn_ra_assert(($cycle5HoldOne['legal_hold_state'] ?? '') === 'active' && ($cycle5HoldOne['deletion_in_progress'] ?? true) === false, 'hold after authorize but before confirm must apply without an in-flight outcome');
$cycle5ConfirmOneRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'destination_sha256' => $cycle5Sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => 0, 'operation' => 'confirm', 'authorisation_id' => $cycle5PermitOne), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$cycle5ConfirmOneResponse = RecordingSignature::verify($control->deletionAuthorisation($cycle5ConfirmOneRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($cycle5ConfirmOneResponse['payload']['authorised'] ?? true) === false && ($cycle5ConfirmOneResponse['payload']['reason'] ?? '') === 'legal_hold_active', 'confirm after WordPress hold must refuse deletion');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE idempotency_key=%s", hash('sha256', 'dzn-recording-event|deletion-start|' . $cycle5PermitOne))) === 0, 'refused confirm must not record deletion_started');
$cycle5HoldOneRelease = $control->setLegalHold((int) $cycle5Row->id, false, 1, 'cycle5_release_after_hold');
dzn_ra_assert(($cycle5HoldOneRelease['legal_hold_state'] ?? '') === 'none', 'cycle5 hold release must apply');
$cycle5Generation = (int) $cycle5HoldOneRelease['version'];
$cycle5AuthorizeTwoRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'destination_sha256' => $cycle5Sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => $cycle5Generation, 'operation' => 'authorize', 'authorisation_id' => ''), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$cycle5AuthorizeTwoResponse = RecordingSignature::verify($control->deletionAuthorisation($cycle5AuthorizeTwoRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
$cycle5PermitTwo = (string) ($cycle5AuthorizeTwoResponse['payload']['authorisation_id'] ?? '');
$cycle5ConfirmTwoRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'destination_sha256' => $cycle5Sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => $cycle5Generation, 'operation' => 'confirm', 'authorisation_id' => $cycle5PermitTwo), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$cycle5ConfirmTwoResponse = RecordingSignature::verify($control->deletionAuthorisation($cycle5ConfirmTwoRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($cycle5ConfirmTwoResponse['payload']['authorised'] ?? false) === true && ($cycle5ConfirmTwoResponse['payload']['operation'] ?? '') === 'confirm' && (string) ($cycle5ConfirmTwoResponse['payload']['authorisation_id'] ?? '') === $cycle5PermitTwo, 'confirm before hold must authorise and bind the permit');
$cycle5StartedAt = (string) ($cycle5ConfirmTwoResponse['payload']['started_at'] ?? '');
dzn_ra_assert($cycle5StartedAt !== '' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE idempotency_key=%s", hash('sha256', 'dzn-recording-event|deletion-start|' . $cycle5PermitTwo))) === 1, 'confirm must persist deletion_started evidence');
$cycle5ConfirmReplayResponse = RecordingSignature::verify($control->deletionAuthorisation($cycle5ConfirmTwoRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($cycle5ConfirmReplayResponse['payload']['authorised'] ?? false) === true && (string) ($cycle5ConfirmReplayResponse['payload']['started_at'] ?? '') === $cycle5StartedAt, 'confirm replay must be idempotent while hold remains clear');
$cycle5HoldTwo = $control->setLegalHold((int) $cycle5Row->id, true, 1, 'cycle5_hold_in_flight');
dzn_ra_assert(($cycle5HoldTwo['legal_hold_state'] ?? '') === 'active' && ($cycle5HoldTwo['deletion_in_progress'] ?? false) === true, 'hold after confirm must return an explicit deletion-in-progress outcome');
dzn_ra_assert(\Delnavazan\Platform\Admin\Controller\RecordingOperationsController::legalHoldStatus(true, $cycle5HoldTwo) === 'legal_hold_applied_deletion_in_progress' && \Delnavazan\Platform\Admin\Controller\RecordingOperationsController::legalHoldStatus(true, ['deletion_in_progress' => false]) === 'legal_hold_applied', 'admin hold status must report deletion-in-progress outcome honestly');
// A proven completion receipt that arrives during the hold is recorded without authorizing new deletion.
$cycle5HeldReceipt = dzn_ra_event($control, array('event' => 'source_deleted', 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'cycle5-held-proven-completion'), 'deleted_source_bytes' => $cycle5Bytes, 'deleted_source_sha256' => $cycle5Sha, 'archive_deleted' => false, 'authorisation_id' => $cycle5PermitTwo, 'source' => 'recorder'));
dzn_ra_assert(($cycle5HeldReceipt['applied'] ?? false) === true && ($cycle5HeldReceipt['state'] ?? '') === RecordingLifecycle::ARCHIVED_VPS_DELETED, 'proven completion receipt arriving after hold must be recorded');
dzn_ra_assert((string) $wpdb->get_var($wpdb->prepare("SELECT legal_hold_state FROM {$p}recordings WHERE id=%d", (int) $cycle5Row->id)) === 'active' && (string) $wpdb->get_var($wpdb->prepare("SELECT authoritative_location FROM {$p}recordings WHERE id=%d", (int) $cycle5Row->id)) === 'mbox', 'held completion must retain the hold and source-only archive authority');
$cycle5HoldTwoRelease = $control->setLegalHold((int) $cycle5Row->id, false, 1, 'cycle5_release_in_flight');
dzn_ra_assert(($cycle5HoldTwoRelease['legal_hold_state'] ?? '') === 'none', 'cycle5 in-flight hold release must apply');
$cycle5Generation = (int) $cycle5HoldTwoRelease['version'];
$cycle5ExpireRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'destination_sha256' => $cycle5Sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => $cycle5Generation, 'operation' => 'authorize', 'authorisation_id' => ''), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$cycle5ExpireResponse = RecordingSignature::verify($control->deletionAuthorisation($cycle5ExpireRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
$cycle5ExpirePermit = (string) ($cycle5ExpireResponse['payload']['authorisation_id'] ?? '');
$cycle5FutureNow = time() + 130;
$cycle5FutureControl = new RecordingControlPlane(null, null, $cycle5FutureNow);
$cycle5ExpiredConfirmRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'destination_sha256' => $cycle5Sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => $cycle5Generation, 'operation' => 'confirm', 'authorisation_id' => $cycle5ExpirePermit), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, $cycle5FutureNow, 120);
$cycle5ExpiredConfirmResponse = RecordingSignature::verify($cycle5FutureControl->deletionAuthorisation($cycle5ExpiredConfirmRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, $cycle5FutureNow);
dzn_ra_assert(($cycle5ExpiredConfirmResponse['payload']['authorised'] ?? true) === false && ($cycle5ExpiredConfirmResponse['payload']['reason'] ?? '') === 'deletion_permit_expired', 'expired deletion permit must refuse confirm');
// A source-only deleted recording still holds the archive; withdrawal must reopen archive deletion.
$cycle5SourceOnly = dzn_ra_event($control, array('event' => 'source_deleted', 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'cycle5-source-only-receipt'), 'deleted_source_bytes' => $cycle5Bytes, 'deleted_source_sha256' => $cycle5Sha, 'archive_deleted' => false, 'authorisation_id' => $cycle5PermitTwo, 'source' => 'recorder'));
dzn_ra_assert(($cycle5SourceOnly['state'] ?? '') === RecordingLifecycle::ARCHIVED_VPS_DELETED && (string) $wpdb->get_var($wpdb->prepare("SELECT authoritative_location FROM {$p}recordings WHERE id=%d", (int) $cycle5Row->id)) === 'mbox', 'source-only deletion must leave the archive as authoritative location');
$cycle5PostSourceWithdraw = $control->withdrawRecording((int) $cycle5Row->id, 1, 'cycle5_after_source_only');
dzn_ra_assert(($cycle5PostSourceWithdraw['state'] ?? '') === RecordingLifecycle::DELETION_REQUIRED && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='withdrawal_disposition' AND state='pending'", (int) $cycle5Row->id)) === 1, 'withdrawal of a source-only deleted recording must reopen archive deletion');
$cycle6ArchiveAuthorizeRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'destination_sha256' => $cycle5Sha, 'delete_archive' => true, 'legal_hold_state' => 'none', 'legal_hold_generation' => $cycle5Generation, 'operation' => 'authorize', 'authorisation_id' => ''), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$cycle6ArchiveAuthorizeResponse = RecordingSignature::verify($control->deletionAuthorisation($cycle6ArchiveAuthorizeRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
$cycle6ArchivePermit = (string) ($cycle6ArchiveAuthorizeResponse['payload']['authorisation_id'] ?? '');
$cycle6ArchiveConfirmRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'destination_sha256' => $cycle5Sha, 'delete_archive' => true, 'legal_hold_state' => 'none', 'legal_hold_generation' => $cycle5Generation, 'operation' => 'confirm', 'authorisation_id' => $cycle6ArchivePermit), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$cycle6ArchiveConfirmResponse = RecordingSignature::verify($control->deletionAuthorisation($cycle6ArchiveConfirmRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($cycle6ArchiveConfirmResponse['payload']['authorised'] ?? false) === true && ($cycle6ArchiveConfirmResponse['payload']['delete_archive'] ?? false) === true, 'withdrawal archive deletion permit must start');
$cycle6DelayedSourceReceipt = dzn_ra_event($control, array('event' => 'source_deleted', 'recording_uid' => $cycle5Uid, 'content_version' => 1, 'idempotency_key' => hash('sha256', 'cycle6-delayed-source-during-archive'), 'deleted_source_bytes' => $cycle5Bytes, 'deleted_source_sha256' => $cycle5Sha, 'archive_deleted' => false, 'authorisation_id' => $cycle5PermitTwo, 'source' => 'recorder'));
dzn_ra_assert(($cycle6DelayedSourceReceipt['state'] ?? '') === RecordingLifecycle::DELETION_REQUIRED, 'delayed source-only receipt during archive deletion must not discharge deletion_required');
$cycle6HoldDuringArchive = $control->setLegalHold((int) $cycle5Row->id, true, 1, 'cycle6_hold_during_archive');
dzn_ra_assert(($cycle6HoldDuringArchive['legal_hold_state'] ?? '') === 'active' && ($cycle6HoldDuringArchive['deletion_in_progress'] ?? false) === true, 'delayed source-only receipt must not clear an outstanding archive-deletion in-flight marker');
$control->setLegalHold((int) $cycle5Row->id, false, 1, 'cycle6_release_after_archive_hold');
$legacyProtocolRequest = RecordingSignature::sign(array('recording_uid' => $cycle5Uid, 'content_version' => 1, 'destination_sha256' => $cycle5Sha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => (int) $cycle6HoldDuringArchive['version'] + 1), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$legacyProtocolResponse = RecordingSignature::verify($control->deletionAuthorisation($legacyProtocolRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($legacyProtocolResponse['payload']['authorised'] ?? true) === false && ($legacyProtocolResponse['payload']['reason'] ?? '') === 'deletion_protocol_unsupported', 'one-phase delete request without protocol version and operation must be refused');

// Legacy released-hold history is immutable and reconciled explicitly without toggling the hold.
$legacyVersionBeforeHold = (int) $wpdb->get_var($wpdb->prepare("SELECT version FROM {$p}recordings WHERE id=%d", (int) $legacyRow->id));
$legacyHoldNow = gmdate('Y-m-d H:i:s');
$legacyAppliedId = hash('sha256', 'legacy-hold-applied-' . (int) $legacyRow->id);
$legacyReleasedId = hash('sha256', 'legacy-hold-released-' . (int) $legacyRow->id);
foreach (array(array('legal_hold_applied', $legacyAppliedId), array('legal_hold_released', $legacyReleasedId)) as $legacyHoldEvent) {
    $inserted = $wpdb->insert($p . 'recording_events', array(
        'uid' => Identifier::uid(), 'recording_id' => (int) $legacyRow->id, 'content_version' => 1,
        'event_type' => $legacyHoldEvent[0], 'expected_state' => RecordingLifecycle::ARCHIVED_VPS_DELETED, 'resulting_state' => RecordingLifecycle::ARCHIVED_VPS_DELETED,
        'idempotency_key' => $legacyHoldEvent[1], 'payload_digest' => RecordingSignature::payloadDigest(array('reason' => 'legacy_hold')),
        'actor_type' => 'system', 'actor_id' => null, 'source' => 'wordpress', 'reason_code' => 'legacy_hold',
        'evidence_json' => RecordingSignature::canonicalJson(array('reason' => 'legacy_hold')),
        'occurred_at' => $legacyHoldNow, 'received_at' => $legacyHoldNow, 'created_at' => $legacyHoldNow,
    ));
    dzn_ra_assert($inserted !== false, 'legacy hold fixture failed: ' . $wpdb->last_error);
}
$legacyReconcile = $control->setLegalHold((int) $legacyRow->id, false, 1, 'legacy_same_state_release');
dzn_ra_assert(($legacyReconcile['idempotent'] ?? false) === true && ($legacyReconcile['legal_hold_state'] ?? '') === 'none' && (int) $wpdb->get_var($wpdb->prepare("SELECT version FROM {$p}recordings WHERE id=%d", (int) $legacyRow->id)) === $legacyVersionBeforeHold, 'same-state legacy release must reconcile generation without toggling hold or version');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE idempotency_key IN (%s,%s)", $legacyAppliedId, $legacyReleasedId)) === 2 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='legal_hold_generation_reconciled'", (int) $legacyRow->id)) === 1, 'legacy hold rows must stay immutable with one explicit reconciliation event');
$legacyAuthorizeRequest = RecordingSignature::sign(array('protocol_version' => RecordingControlPlane::DELETION_PROTOCOL_VERSION, 'recording_uid' => $legacyUid, 'content_version' => 1, 'destination_sha256' => $legacySha, 'delete_archive' => false, 'legal_hold_state' => 'none', 'legal_hold_generation' => 0, 'operation' => 'authorize', 'authorisation_id' => ''), DZN_RECORDING_SERVICE_SECRET, RecordingFeatureFlags::serviceKeyId(), RecordingControlPlane::DELETION_AUDIENCE, time(), 120);
$legacyAuthorizeResponse = RecordingSignature::verify($control->deletionAuthorisation($legacyAuthorizeRequest), DZN_RECORDING_SERVICE_SECRET, RecordingControlPlane::DELETION_RESPONSE_AUDIENCE, time());
dzn_ra_assert(($legacyAuthorizeResponse['payload']['authorised'] ?? false) === true && (int) ($legacyAuthorizeResponse['payload']['legal_hold_generation'] ?? -1) === 0, 'legacy released hold must authorize deletion after explicit generation reconciliation');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_events WHERE recording_id=%d AND event_type='legal_hold_generation_reconciled'", (int) $legacyRow->id)) === 1, 'legacy reconciliation must not duplicate on later authorization');

// A second withdrawal on an already fully deleted recording stays terminal and queues no work.
$legacyWithdrawalCommandsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='withdrawal_disposition'", (int) $legacyRow->id));
$legacySecondWithdraw = $control->withdrawRecording((int) $legacyRow->id, 1, 'legacy_second_withdrawal');
dzn_ra_assert(($legacySecondWithdraw['state'] ?? '') === RecordingLifecycle::ARCHIVED_VPS_DELETED && ($legacySecondWithdraw['applied'] ?? true) === false && ($legacySecondWithdraw['reason'] ?? '') === 'withdrawal_already_deleted', 'second withdrawal must not reopen a fully deleted recording');
dzn_ra_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_commands WHERE recording_id=%d AND command_type='withdrawal_disposition'", (int) $legacyRow->id)) === $legacyWithdrawalCommandsBefore, 'terminal second withdrawal must not queue withdrawal disposition');

// A failed legal-hold event lookup fails closed instead of treating it as no history.
$eventsTable = $p . 'recording_events';
$eventsBackup = $p . 'recording_events_bak_' . bin2hex(random_bytes(3));
if ($wpdb->query("RENAME TABLE {$eventsTable} TO {$eventsBackup}") === false) throw new RuntimeException('events backup fixture: ' . $wpdb->last_error);
$eventsReadFailed = '';
try {
    $control->deletionAuthorisation($legacyAuthorizeRequest);
} catch (RuntimeException $error) { $eventsReadFailed = $error->getMessage(); } finally {
    if ($wpdb->query("RENAME TABLE {$eventsBackup} TO {$eventsTable}") === false) throw new RuntimeException('events restore fixture: ' . $wpdb->last_error);
}
dzn_ra_assert($eventsReadFailed === 'recording_persistence_failed', 'failed legal-hold event lookup must fail closed rather than return generation zero');

echo "Recording archive behavior runtime: PASS\n";
