<?php
/** Booking recovery after a blocked co-host reuses the exact classroom row and provider references. */
namespace Delnavazan\Platform\Core\Application {
    final class ProviderReferenceVault {
        public function open(string $kind,int $mappingId,object|array $row): array { return (array) ($row->references ?? array()); }
        public function seal(string $kind,int $mappingId,array $references): array { return array('references' => $references); }
    }
    final class RecordingDecisionAuthorityService {
        public function lessonRecordingEligibility(int $lessonId): array { return array('eligible' => false); }
    }
}
namespace Delnavazan\Platform\Core\Support {
    final class Identifier { public static function uid(): string { return '01ARZ3NDEKTSV4RRFFQ69G5FAA'; } }
}
namespace Delnavazan\Platform\Integrations\GoogleWorkspace {
    final class GoogleWorkspaceOAuthService {
        public static function configured(): bool { return true; }
        public function health(): array { return array('state' => 'connected'); }
    }
    final class GoogleWorkspaceApiClient {
        public array $calls = array();
        public int $memberStatus = 200;
        public string $memberErrorClass = '';
        public int $spaceStatus = 200;
        public string $spaceErrorClass = '';
        public int $patchStatus = 200;
        public string $patchErrorClass = '';
        public bool $legacyReplacement = false;
        public bool $replacementAttached = false;
        public bool $applyPatchConfig = true;
        public bool $patched = false;
        public bool $omitSpaceName = false;
        public ?array $artifactConfigAfterPatch = null;
        public ?int $spaceStatusAfterPatch = null;
        public ?string $spaceNameAfterPatch = null;
        public array $patches = array();
        public array $artifactConfig = array(
            'recordingConfig' => array('autoRecordingGeneration' => 'OFF'),
            'transcriptionConfig' => array('autoTranscriptionGeneration' => 'OFF'),
        );
        public function createSpace(): array { $this->calls[] = array('createSpace'); return array('status' => 200, 'body' => array('name' => 'spaces/abc-defg-hij', 'meetingUri' => 'https://meet.google.com/abc-defg-hij', 'meetingCode' => 'abc-defg-hij')); }
        public function getSpace(string $code): array {
            $this->calls[] = array('getSpace', $code);
            $status = ($this->patched && $this->spaceStatusAfterPatch !== null) ? $this->spaceStatusAfterPatch : $this->spaceStatus;
            if ($status < 200 || $status >= 300) return array('status' => $status, 'body' => array(), 'error_class' => $this->spaceErrorClass);
            $name = ($this->patched && $this->spaceNameAfterPatch !== null) ? $this->spaceNameAfterPatch : 'spaces/abc-defg-hij';
            if ($this->omitSpaceName) $name = '';
            $config = ($this->patched && $this->artifactConfigAfterPatch !== null) ? $this->artifactConfigAfterPatch : $this->artifactConfig;
            return array('status' => $status, 'body' => array('name' => $name, 'meetingUri' => 'https://meet.google.com/abc-defg-hij', 'config' => array('artifactConfig' => $config)), 'error_class' => $this->spaceErrorClass);
        }
        public function createMember(string $space,string $email,string $role='COHOST'): array {
            $this->calls[] = array('createMember', $space, $email, $role);
            return array('status' => $this->memberStatus, 'body' => array(), 'error_class' => $this->memberErrorClass);
        }
        public function listMembers(string $space): array {
            $this->calls[] = array('listMembers', $space);
            if ($this->memberStatus < 200 || $this->memberStatus >= 300) return array('status' => $this->memberStatus, 'body' => array(), 'error_class' => $this->memberErrorClass);
            return array('status' => 200, 'body' => array('members' => array(array('email' => 'teacher@example.test', 'role' => 'COHOST'))));
        }
        public function patchSpace(string $space,array $config,?string $mask=null): array {
            $this->calls[] = array('patchSpace', $space);
            $this->patches[] = array('space' => $space, 'config' => $config, 'mask' => $mask);
            if ($this->patchStatus >= 200 && $this->patchStatus < 300) {
                $this->patched = true;
                if ($this->applyPatchConfig && isset($config['config']['artifactConfig'])) {
                    $this->artifactConfig = $config['config']['artifactConfig'];
                }
            }
            return array('status' => $this->patchStatus, 'body' => array(), 'error_class' => $this->patchErrorClass);
        }
        public function createCalendarEvent(array $body): array { throw new \RuntimeException('A recovered booking must reuse its existing event.'); }
        public function getCalendarEvent(string $eventId): array {
            if (!$this->legacyReplacement) throw new \RuntimeException('An app-owned recovered booking must reuse its sealed event.');
            $this->calls[] = array('getCalendarEvent', $eventId);
            $code = $this->replacementAttached ? 'abc-defg-hij' : 'old-meet-xyz';
            return array('status' => 200, 'body' => array('id' => $eventId, 'conferenceData' => array('conferenceId' => $code), 'hangoutLink' => 'https://meet.google.com/' . $code), 'error_class' => null);
        }
        public function updateCalendarEvent(string $eventId,array $event): array {
            $this->calls[] = array('updateCalendarEvent', $eventId, $event);
            $this->replacementAttached = true;
            return array('status' => 200, 'body' => array('id' => $eventId, 'conferenceData' => $event['conferenceData'], 'hangoutLink' => 'https://meet.google.com/abc-defg-hij'), 'error_class' => null);
        }
    }
    final class GoogleWorkspaceRepository {
        public array $rows;
        public int $inserted = 0;
        public array $updates = array();
        public function __construct() {
            $this->rows = array((object) array(
                'id' => 9, 'uid' => 'CLASS-9', 'booking_confirmation_id' => 9, 'lesson_id' => null,
                'classroom_state' => 'blocked', 'cohost_state' => 'blocked',
                'failure_reason_code' => 'meet_cohost_assignment_blocked',
                'cohost_error_code' => 'meet_cohost_assignment_refused',
                'cohost_attempt_count' => 6, 'cohost_next_attempt_at' => null,
                'cohost_exception_state' => null, 'cohost_exception_approved_by' => null,
                'cohost_exception_approved_at' => null, 'cohost_exception_reason' => null,
                'active_slot' => null, 'version' => 3, 'recording_state' => 'disabled',
                'starts_at_utc' => gmdate('Y-m-d H:i:s', time()+3600), 'ends_at_utc' => gmdate('Y-m-d H:i:s', time()+5400),
                'schedule_timezone' => 'Asia/Tehran', 'last_provider_response_code' => 403,
            ));
        }
        public function bookingConfirmation(int $id,bool $lock=false): ?object {
            if ($id !== 9) return null;
            return (object) array(
                'id' => 9, 'uid' => 'CONFIRM-9', 'booking_request_id' => 9, 'teacher_id' => 10,
                'state' => 'failed', 'version' => 5, 'starts_at_utc' => gmdate('Y-m-d H:i:s', time()+3600),
                'ends_at_utc' => gmdate('Y-m-d H:i:s', time()+5400), 'schedule_timezone' => 'Asia/Tehran',
                'teacher_email' => 'teacher@example.test', 'student_email' => 'student@example.test',
                'teacher_name' => 'Teacher', 'student_name' => 'Student',
            );
        }
        public function activeClassroomForBooking(int $confirmationId,bool $lock=false): ?object {
            foreach ($this->rows as $row) if ((int) ($row->booking_confirmation_id ?? 0) === $confirmationId && (int) ($row->active_slot ?? 0) === 1) return $row;
            return null;
        }
        public function latestClassroomForBooking(int $confirmationId): ?object {
            $found = null;
            foreach ($this->rows as $row) if ((int) ($row->booking_confirmation_id ?? 0) === $confirmationId) $found = $row;
            return $found;
        }
        public function classroom(int $id,bool $lock=false): ?object {
            foreach ($this->rows as $row) if ((int) $row->id === $id) return $row;
            return null;
        }
        public function updateClassroom(int $id,array $data,array $where): int {
            foreach ($this->rows as $row) {
                if ((int) $row->id !== $id) continue;
                foreach ($data as $key => $value) $row->{$key} = $value;
                $this->updates[] = $data;
                return 1;
            }
            return 0;
        }
        public function insertClassroom(array $data): int { $this->inserted++; return 100 + $this->inserted; }
        public ?object $reference = null;
        public function reference(int $classroomId,bool $lock=false): ?object {
            if ($this->reference !== null) return $this->reference;
            return (object) array(
                'id' => 1, 'classroom_id' => $classroomId, 'state' => 'active', 'active_slot' => 1,
                'references' => array(
                    'provider_object_reference' => 'event9',
                    'join_uri_reference' => 'https://meet.google.com/abc-defg-hij',
                    'space_name' => 'spaces/abc-defg-hij',
                    'space_origin' => 'app',
                    'space_organizer' => 'classroom@delnavazan.com',
                ),
            );
        }
        public function insertReference(array $data): int {
            $this->reference = (object) array('id' => 1, 'classroom_id' => (int) ($data['classroom_id'] ?? 0), 'state' => 'active', 'active_slot' => 1, 'references' => $data['references'] ?? array());
            return 1;
        }
        public function retireReference(int $id,int $actor,string $now): int { $this->reference = null; return 1; }
        public array $events = array();
        public function insertEvent(array $data): int { $this->events[] = $data; return 1; }
        public function openAlert(int $classroomId,string $code): ?object { return null; }
        public function insertAlert(array $data): int { return 1; }
        public function teacherEmail(int $teacherId): string { return 'teacher@example.test'; }
    }
}

namespace {
    function get_current_user_id(): int { return 1; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function do_action(string $hook, mixed ...$args): void {}

    require_once dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceFeatureFlags.php';
    require_once dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomRule.php';
    require_once dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/MeetCoHostRule.php';
    require_once dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/MeetProvisioningRule.php';
    require_once dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/MeetClassroomRetryRule.php';
    require_once dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomService.php';

    use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceApiClient;
    use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomService;
    use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceOAuthService;
    use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository;
    use Delnavazan\Platform\Core\Application\ProviderReferenceVault;
    use Delnavazan\Platform\Core\Application\RecordingDecisionAuthorityService;

    final class DznMeetWithdrawalFakeWpdb {
        public string $prefix = 'wp_';
        public array $ids = array('9');
        public function prepare(string $query, ...$args): string { return $query; }
        public function get_col(string $query): array { return $this->ids; }
    }
    $GLOBALS['wpdb'] = new DznMeetWithdrawalFakeWpdb();

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

    $repo = new GoogleWorkspaceRepository();
    $api = new GoogleWorkspaceApiClient();
    $service = new GoogleWorkspaceClassroomService($repo, $api, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService());

    $recovered = $service->ensureForBooking(9);
    $assert(($recovered['state'] ?? '') === 'ready' && ($recovered['cohost_state'] ?? '') === 'verified', 'A corrected policy must recover the blocked booking.');
    $assert($repo->inserted === 0, 'Booking recovery must not create a second classroom row.');
    $assert(count($repo->rows) === 1 && (int) $repo->rows[0]->active_slot === 1, 'Booking recovery must reactivate the existing row.');
    $assert($api->calls === array(array('getSpace', 'spaces/abc-defg-hij'), array('patchSpace', 'spaces/abc-defg-hij'), array('createMember', 'spaces/abc-defg-hij', 'teacher@example.test', 'COHOST'), array('listMembers', 'spaces/abc-defg-hij')), 'Booking recovery must reuse the existing app-owned space and call the provider once.');
    $assert(($repo->rows[0]->cohost_state ?? '') === 'verified' && property_exists($repo->rows[0], 'failure_reason_code') && $repo->rows[0]->failure_reason_code === null, 'Verified co-host recovery must clear the block only after provider verification.');
    $assert(property_exists($repo->rows[0], 'cohost_exception_state') && $repo->rows[0]->cohost_exception_state === null, 'Recovery must not silently create a co-host exception.');
    $assert(!empty($repo->events) && $repo->events[0]['created_by'] === 1 && $repo->events[0]['reason_code'] === 'booking_projection_retry', 'The row reuse must be audited with its administrator actor.');

    // A converged disabled classroom verifies the CURRENT provider configuration before it
    // refreshes the hourly guard. Provider OFF is required for the already_disabled short-circuit.
    $api->calls = array();
    $repo->rows[0]->recording_consent_at = '2000-01-01 00:00:00';
    $sync = $service->syncRecordingConfiguration(9);
    $assert(($sync['reason'] ?? '') === 'already_disabled' && !empty($sync['provider_verified']), 'A converged classroom must verify current provider OFF before short-circuiting.');
    $assert($api->calls === array(array('getSpace', 'spaces/abc-defg-hij')), 'The already-disabled path must read the current provider capture state and space identity in one call without patching when the provider confirms OFF.');
    $assert((string) $repo->rows[0]->recording_consent_at > '2000-01-01 00:00:00', 'The hourly guard timestamp may refresh only after the current provider OFF state is verified.');
    $api->calls = array();
    $repo->rows[0]->recording_consent_at = gmdate('Y-m-d H:i:s', time() - 86400);
    $stale = $service->syncRecordingConfiguration(9);
    $assert(($stale['reason'] ?? '') === 'already_disabled' && $api->calls === array(array('getSpace', 'spaces/abc-defg-hij')), 'A stale evaluation timestamp must still verify provider OFF without patching when already converged.');

    // If the provider reports capture enabled (stale local row), convergence must patch OFF now.
    $api->artifactConfig = array(
        'recordingConfig' => array('autoRecordingGeneration' => 'ON'),
        'transcriptionConfig' => array('autoTranscriptionGeneration' => 'ON'),
    );
    $api->calls = array();
    $api->patches = array();
    $repo->events = array();
    $recheck = $service->syncRecordingConfiguration(9);
    $assert(!empty($recheck['updated']) && ($recheck['recording_state'] ?? '') === 'disabled', 'A stale disabled row must not hide current provider capture ON; the OFF patch must run and succeed.');
    $assert(count($api->patches) === 1 && ($api->patches[0]['config']['config']['artifactConfig']['recordingConfig']['autoRecordingGeneration'] ?? '') === 'OFF' && ($api->patches[0]['config']['config']['artifactConfig']['transcriptionConfig']['autoTranscriptionGeneration'] ?? '') === 'OFF', 'A provider recheck that reports ON must apply the explicit recording and transcription OFF patch.');

    // An unreadable provider read-back must not trust the stored disabled row either: apply the
    // OFF patch. A 2xx PATCH remains accepted when the provider omits/read fails artifact fields.
    $api->calls = array();
    $api->patches = array();
    $api->artifactConfig = array();
    $unverified = $service->syncRecordingConfiguration(9);
    $assert(!empty($unverified['updated']) && ($unverified['recording_state'] ?? '') === 'disabled', 'An unconfirmed provider read-back must fall through to the OFF patch.');
    $assert(count(array_filter($api->calls, static fn(array $call): bool => ($call[0] ?? '') === 'patchSpace')) === 1, 'An unconfirmed provider read-back must still issue one provider OFF patch.');
    $api->artifactConfig = array(
        'recordingConfig' => array('autoRecordingGeneration' => 'OFF'),
        'transcriptionConfig' => array('autoTranscriptionGeneration' => 'OFF'),
    );

    // A withdrawal forces a fresh provider PATCH even when the local row and provider both say OFF.
    $api->calls = array();
    $api->patches = array();
    $forced = $service->syncRecordingConfiguration(9, true);
    $assert(!empty($forced['updated']) && ($forced['recording_state'] ?? '') === 'disabled', 'A forced withdrawal recheck must patch the provider even when already disabled.');
    $assert(count(array_filter($api->calls, static fn(array $call): bool => ($call[0] ?? '') === 'patchSpace')) === 1, 'A forced withdrawal recheck must not take the already-disabled short-circuit.');
    $api->calls = array();
    $api->patches = array();
    $withdrawn = $service->disableCaptureForSubject('student', 5, 'recording_consent_withdrawn');
    $assert(($withdrawn['updated'] ?? 0) === 1 && ($withdrawn['failed'] ?? 0) === 0 && !empty($withdrawn['classrooms'][0]['updated']), 'Withdrawal convergence must force a provider recheck for each active classroom.');
    $assert(count(array_filter($api->calls, static fn(array $call): bool => ($call[0] ?? '') === 'patchSpace')) === 1, 'Withdrawal must issue a current provider OFF patch instead of trusting the stored disabled row.');

    // A transient provider read failure on an already-disabled classroom must fail recording
    // convergence without corrupting provisioning state or the active slot.
    $repoReadFail = new GoogleWorkspaceRepository();
    $repoReadFail->rows[0]->classroom_state = 'ready';
    $repoReadFail->rows[0]->cohost_state = 'verified';
    $repoReadFail->rows[0]->active_slot = 1;
    $repoReadFail->reference = $repo->reference;
    $repoReadFail->rows[0]->recording_state = 'disabled';
    $repoReadFail->rows[0]->recording_consent_digest = $repo->rows[0]->recording_consent_digest;
    $repoReadFail->rows[0]->recording_consent_at = '2000-01-01 00:00:00';
    $apiReadFail = new GoogleWorkspaceApiClient();
    $apiReadFail->spaceStatus = 503;
    $readFail = (new GoogleWorkspaceClassroomService($repoReadFail, $apiReadFail, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(empty($readFail['updated']) && ($readFail['reason'] ?? '') === 'meet_recording_config_failed', 'A provider read failure while verifying an already-disabled classroom must fail capture convergence.');
    $assert((string) $repoReadFail->rows[0]->recording_state === 'reconciliation_failed', 'A provider read failure during capture verification must mark recording reconciliation_failed.');
    $assert((string) $repoReadFail->rows[0]->classroom_state === 'ready' && (int) $repoReadFail->rows[0]->active_slot === 1, 'A capture verification read failure must not corrupt classroom provisioning state or the active slot.');
    $assert(empty(array_filter($apiReadFail->calls, static fn(array $call): bool => ($call[0] ?? '') === 'patchSpace')), 'A failed provider read must not issue an unverified patch.');

    // Repeated provider read failures and forced withdrawal must preserve provisioning/co-host
    // state on every attempt, not fall through to the provisioning failure writer on retry.
    $repoRepeat = new GoogleWorkspaceRepository();
    $repoRepeat->rows[0]->classroom_state = 'ready';
    $repoRepeat->rows[0]->cohost_state = 'verified';
    $repoRepeat->rows[0]->active_slot = 1;
    $repoRepeat->rows[0]->recording_state = 'disabled';
    $repoRepeat->rows[0]->recording_consent_digest = $repo->rows[0]->recording_consent_digest;
    $repoRepeat->reference = $repo->reference;
    $apiRepeat = new GoogleWorkspaceApiClient();
    $apiRepeat->spaceStatus = 503;
    $repeatService = new GoogleWorkspaceClassroomService($repoRepeat, $apiRepeat, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService());
    $firstFail = $repeatService->syncRecordingConfiguration(9);
    $secondFail = $repeatService->syncRecordingConfiguration(9);
    $assert(empty($firstFail['updated']) && empty($secondFail['updated']) && ($secondFail['reason'] ?? '') === 'meet_recording_config_failed', 'Repeated provider read failures must keep failing capture convergence.');
    $assert((string) $repoRepeat->rows[0]->classroom_state === 'ready' && (string) $repoRepeat->rows[0]->cohost_state === 'verified' && (int) $repoRepeat->rows[0]->active_slot === 1, 'Repeated capture read failures must preserve classroom provisioning, co-host and active-slot fields.');
    $assert(count($apiRepeat->patches) === 0, 'A failed capture provider read must not issue an unverified PATCH.');
    $GLOBALS['wpdb']->ids = array('9');
    $forcedFail = $repeatService->disableCaptureForSubject('student', 5, 'recording_consent_withdrawn');
    $assert(($forcedFail['updated'] ?? 0) === 0 && ($forcedFail['failed'] ?? 0) === 1, 'Forced withdrawal provider failures must be counted as failed, not skipped.');
    $assert((string) $repoRepeat->rows[0]->classroom_state === 'ready' && (string) $repoRepeat->rows[0]->cohost_state === 'verified' && (int) $repoRepeat->rows[0]->active_slot === 1, 'Forced withdrawal read failure must preserve classroom provisioning, co-host and active-slot fields.');
    $assert((string) $repoRepeat->rows[0]->recording_state === 'reconciliation_failed', 'Forced withdrawal read failure must mark only recording convergence failed.');

    // Post-PATCH read-back must prove both fields OFF on the exact same space; one explicit ON
    // with the other omitted is contradictory and must not mark disabled/advance the guard.
    $repoPartial = new GoogleWorkspaceRepository();
    $repoPartial->rows[0]->classroom_state = 'ready';
    $repoPartial->rows[0]->cohost_state = 'verified';
    $repoPartial->rows[0]->active_slot = 1;
    $repoPartial->rows[0]->recording_state = 'configured';
    $repoPartial->rows[0]->recording_consent_digest = null;
    $repoPartial->rows[0]->recording_consent_at = null;
    $apiPartial = new GoogleWorkspaceApiClient();
    $apiPartial->applyPatchConfig = false;
    $apiPartial->artifactConfigAfterPatch = array('recordingConfig' => array('autoRecordingGeneration' => 'ON'));
    $partial = (new GoogleWorkspaceClassroomService($repoPartial, $apiPartial, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(empty($partial['updated']) && ($partial['reason'] ?? '') === 'meet_recording_config_failed' && ($partial['error_class'] ?? '') === 'provider_config_not_applied', 'One explicit ON field with the other omitted must fail convergence as contradictory.');
    $assert((string) $repoPartial->rows[0]->recording_state === 'reconciliation_failed' && $repoPartial->rows[0]->recording_consent_at === null, 'Contradictory read-back must not claim disabled or advance the hourly guard.');
    $assert((string) $repoPartial->rows[0]->classroom_state === 'ready' && (string) $repoPartial->rows[0]->cohost_state === 'verified' && (int) $repoPartial->rows[0]->active_slot === 1, 'Post-PATCH read-back failure must not mutate provisioning fields.');

    // Post-PATCH unreadable response must not claim verified OFF or advance the guard.
    $repoUnverified = new GoogleWorkspaceRepository();
    $repoUnverified->rows[0]->classroom_state = 'ready';
    $repoUnverified->rows[0]->cohost_state = 'verified';
    $repoUnverified->rows[0]->active_slot = 1;
    $repoUnverified->rows[0]->recording_state = 'configured';
    $repoUnverified->rows[0]->recording_consent_digest = null;
    $repoUnverified->rows[0]->recording_consent_at = null;
    $apiUnverified = new GoogleWorkspaceApiClient();
    $apiUnverified->spaceStatusAfterPatch = 503;
    $unverifiedPost = (new GoogleWorkspaceClassroomService($repoUnverified, $apiUnverified, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(empty($unverifiedPost['updated']) && ($unverifiedPost['reason'] ?? '') === 'meet_recording_config_failed' && ($unverifiedPost['error_class'] ?? '') === 'provider_readback_unverified', 'An unavailable post-PATCH read-back must fail as unverified.');
    $assert((string) $repoUnverified->rows[0]->recording_state === 'reconciliation_failed' && $repoUnverified->rows[0]->recording_consent_at === null, 'Unverified post-PATCH read-back must not claim disabled or advance the hourly guard.');
    $assert((string) $repoUnverified->rows[0]->classroom_state === 'ready' && (string) $repoUnverified->rows[0]->cohost_state === 'verified' && (int) $repoUnverified->rows[0]->active_slot === 1, 'Unverified post-PATCH read-back must not mutate provisioning fields.');

    // Identity must be present and match on both the initial and post-PATCH reads.
    $repoIdentity = new GoogleWorkspaceRepository();
    $repoIdentity->rows[0]->classroom_state = 'failed';
    $repoIdentity->rows[0]->cohost_state = 'blocked';
    $repoIdentity->rows[0]->failure_reason_code = 'meet_cohost_assignment_blocked';
    $repoIdentity->rows[0]->active_slot = 1;
    $repoIdentity->rows[0]->recording_state = 'configured';
    $repoIdentity->rows[0]->recording_consent_digest = null;
    $apiIdentity = new GoogleWorkspaceApiClient();
    $apiIdentity->spaceNameAfterPatch = 'spaces/OtherSpace_999';
    $identity = (new GoogleWorkspaceClassroomService($repoIdentity, $apiIdentity, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(empty($identity['updated']) && ($identity['reason'] ?? '') === 'meet_recording_config_failed' && ($identity['error_class'] ?? '') === 'provider_readback_unverified', 'A post-PATCH response naming a different space must fail read-back verification.');
    $assert((string) $repoIdentity->rows[0]->recording_state === 'reconciliation_failed' && (string) $repoIdentity->rows[0]->failure_reason_code === 'meet_cohost_assignment_blocked', 'Identity-mismatched read-back must preserve the provisioning failure reason.');
    $assert((string) $repoIdentity->rows[0]->classroom_state === 'failed' && (string) $repoIdentity->rows[0]->cohost_state === 'blocked' && (int) $repoIdentity->rows[0]->active_slot === 1, 'Identity-mismatched read-back must preserve classroom/co-host/active-slot state.');

    $repoNoName = new GoogleWorkspaceRepository();
    $repoNoName->rows[0]->classroom_state = 'ready';
    $repoNoName->rows[0]->cohost_state = 'verified';
    $repoNoName->rows[0]->active_slot = 1;
    $repoNoName->rows[0]->recording_state = 'disabled';
    $repoNoName->rows[0]->recording_consent_digest = $repo->rows[0]->recording_consent_digest;
    $repoNoName->rows[0]->recording_consent_at = null;
    $apiNoName = new GoogleWorkspaceApiClient();
    $apiNoName->omitSpaceName = true;
    $noName = (new GoogleWorkspaceClassroomService($repoNoName, $apiNoName, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(empty($noName['updated']) && ($noName['reason'] ?? '') === 'meet_recording_config_failed', 'A provider response without the space identity must not produce a verified OFF verdict.');
    $assert($repoNoName->rows[0]->recording_consent_at === null && (string) $repoNoName->rows[0]->classroom_state === 'ready' && (int) $repoNoName->rows[0]->active_slot === 1, 'Identity-less read must not advance the guard or mutate provisioning state.');

    // A provider that still reports capture ON after a 2xx PATCH is a failed convergence.
    $repoReadback = new GoogleWorkspaceRepository();
    $repoReadback->rows[0]->classroom_state = 'ready';
    $repoReadback->rows[0]->cohost_state = 'verified';
    $repoReadback->rows[0]->recording_state = 'configured';
    $repoReadback->rows[0]->recording_consent_digest = null;
    $apiReadback = new GoogleWorkspaceApiClient();
    $apiReadback->applyPatchConfig = false;
    $apiReadback->artifactConfig = array(
        'recordingConfig' => array('autoRecordingGeneration' => 'ON'),
        'transcriptionConfig' => array('autoTranscriptionGeneration' => 'OFF'),
    );
    $readback = (new GoogleWorkspaceClassroomService($repoReadback, $apiReadback, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(empty($readback['updated']) && ($readback['reason'] ?? '') === 'meet_recording_config_failed' && ($readback['error_class'] ?? '') === 'provider_config_not_applied', 'A provider read-back that still reports capture ON must fail convergence.');
    $assert((string) $repoReadback->rows[0]->recording_state === 'reconciliation_failed', 'A contradictory provider read-back must persist reconciliation_failed, not claim disabled.');

    // Containment convergence is not gated on co-host/classroom readiness: a failed/blocked
    // classroom with an open provider reference must still be patched OFF.
    $repoNonReady = new GoogleWorkspaceRepository();
    $repoNonReady->rows[0]->classroom_state = 'failed';
    $repoNonReady->rows[0]->cohost_state = 'blocked';
    $repoNonReady->rows[0]->recording_state = 'configured';
    $repoNonReady->rows[0]->recording_consent_digest = null;
    $apiNonReady = new GoogleWorkspaceApiClient();
    $nonReady = (new GoogleWorkspaceClassroomService($repoNonReady, $apiNonReady, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(!empty($nonReady['updated']) && ($nonReady['recording_state'] ?? '') === 'disabled', 'A non-ready classroom must still converge recording/transcription OFF.');
    $assert(count(array_filter($apiNonReady->calls, static fn(array $call): bool => ($call[0] ?? '') === 'patchSpace')) === 1, 'A non-ready classroom must receive the capture-OFF provider patch.');
    $assert((string) $repoNonReady->rows[0]->recording_state === 'disabled', 'A non-ready classroom must persist recording_state disabled after convergence.');
    $assert((string) ($repoNonReady->rows[0]->failure_reason_code ?? '') === 'meet_cohost_assignment_blocked', 'A successful OFF patch must preserve a non-recording provisioning failure reason.');
    $assert((string) $repoNonReady->rows[0]->classroom_state === 'failed' && (string) $repoNonReady->rows[0]->cohost_state === 'blocked', 'Capture convergence must not change provisioning or co-host states.');

    // A failed capture-OFF patch on a non-ready classroom must not overwrite the provisioning
    // refusal code with a recording failure code (which could change retry classification).
    $repoBlockedFail = new GoogleWorkspaceRepository();
    $repoBlockedFail->rows[0]->classroom_state = 'failed';
    $repoBlockedFail->rows[0]->cohost_state = 'blocked';
    $repoBlockedFail->rows[0]->failure_reason_code = 'meet_cohost_assignment_refused';
    $repoBlockedFail->rows[0]->recording_state = 'configured';
    $repoBlockedFail->rows[0]->recording_consent_digest = null;
    $apiBlockedFail = new GoogleWorkspaceApiClient();
    $apiBlockedFail->patchStatus = 403;
    $apiBlockedFail->patchErrorClass = 'permission_denied';
    $blockedFail = (new GoogleWorkspaceClassroomService($repoBlockedFail, $apiBlockedFail, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(($blockedFail['reason'] ?? '') === 'meet_recording_config_failed', 'A refused capture-OFF patch must report the recording failure.');
    $assert((string) $repoBlockedFail->rows[0]->recording_state === 'reconciliation_failed', 'A refused capture-OFF patch must persist reconciliation_failed.');
    $assert((string) $repoBlockedFail->rows[0]->failure_reason_code === 'meet_cohost_assignment_refused', 'A failed capture-OFF patch must preserve the provisioning refusal code.');

    // A recording-owned failure code is still cleared by successful convergence.
    $repoRecordingFailure = new GoogleWorkspaceRepository();
    $repoRecordingFailure->rows[0]->classroom_state = 'failed';
    $repoRecordingFailure->rows[0]->cohost_state = 'blocked';
    $repoRecordingFailure->rows[0]->failure_reason_code = 'meet_recording_config_failed';
    $repoRecordingFailure->rows[0]->recording_state = 'reconciliation_failed';
    $repoRecordingFailure->rows[0]->recording_consent_digest = null;
    $apiRecordingFailure = new GoogleWorkspaceApiClient();
    $recordingRecovered = (new GoogleWorkspaceClassroomService($repoRecordingFailure, $apiRecordingFailure, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(!empty($recordingRecovered['updated']) && $repoRecordingFailure->rows[0]->failure_reason_code === null, 'Successful convergence must clear a recording-owned failure code.');

    // A sealed app-owned space whose Calendar event reference is still pending (no
    // provider_object_reference) must still converge capture OFF.
    $repoSpaceOnly = new GoogleWorkspaceRepository();
    $repoSpaceOnly->rows[0]->classroom_state = 'ready';
    $repoSpaceOnly->rows[0]->cohost_state = 'verified';
    $repoSpaceOnly->rows[0]->recording_state = 'configured';
    $repoSpaceOnly->rows[0]->recording_consent_digest = null;
    $repoSpaceOnly->reference = (object) array(
        'id' => 11, 'classroom_id' => 9, 'state' => 'active', 'active_slot' => 1,
        'references' => array(
            'join_uri_reference' => 'https://meet.google.com/abc-defg-hij',
            'space_name' => 'spaces/abc-defg-hij',
            'space_origin' => 'app',
        ),
    );
    $apiSpaceOnly = new GoogleWorkspaceApiClient();
    $spaceOnly = (new GoogleWorkspaceClassroomService($repoSpaceOnly, $apiSpaceOnly, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(!empty($spaceOnly['updated']) && ($spaceOnly['recording_state'] ?? '') === 'disabled', 'A space-only app-owned reference must converge capture OFF.');
    $assert(count(array_filter($apiSpaceOnly->calls, static fn(array $call): bool => ($call[0] ?? '') === 'patchSpace')) === 1, 'A space-only app-owned reference must receive the capture-OFF provider patch.');

    // A Calendar-origin space-only reference is not app-manageable and must fail closed without a provider patch.
    $repoForeign = new GoogleWorkspaceRepository();
    $repoForeign->rows[0]->classroom_state = 'ready';
    $repoForeign->rows[0]->cohost_state = 'verified';
    $repoForeign->rows[0]->recording_state = 'configured';
    $repoForeign->rows[0]->recording_consent_digest = null;
    $repoForeign->reference = (object) array(
        'id' => 12, 'classroom_id' => 9, 'state' => 'active', 'active_slot' => 1,
        'references' => array(
            'join_uri_reference' => 'https://meet.google.com/abc-defg-hij',
            'space_name' => 'spaces/abc-defg-hij',
            'space_origin' => 'calendar',
        ),
    );
    $apiForeign = new GoogleWorkspaceApiClient();
    $foreign = (new GoogleWorkspaceClassroomService($repoForeign, $apiForeign, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService()))->syncRecordingConfiguration(9);
    $assert(($foreign['reason'] ?? '') === 'reference_unavailable', 'A Calendar-origin space-only reference must fail closed as unavailable.');
    $assert($apiForeign->calls === array(), 'A non-app space-only reference must not call the provider.');
    $assert((string) $repoForeign->rows[0]->recording_state === 'configured', 'A non-app space-only reference must not claim recording disabled.');

    // Still-refused provider membership remains blocked on the same row and never falls back.
    $repo2 = new GoogleWorkspaceRepository();
    $api2 = new GoogleWorkspaceApiClient();
    $api2->memberStatus = 403;
    $api2->memberErrorClass = 'permission_denied';
    $service2 = new GoogleWorkspaceClassroomService($repo2, $api2, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService());
    $refused = false;
    try { $service2->ensureForBooking(9); }
    catch (RuntimeException $error) { $refused = $error->getMessage() === 'meet_cohost_assignment_blocked'; }
    $assert($refused, 'A still-refused co-host must remain a terminal block.');
    $assert($repo2->inserted === 0 && count($repo2->rows) === 1, 'A refused recovery must not duplicate the classroom row.');
    $assert((string) $repo2->rows[0]->classroom_state === 'blocked' && (string) $repo2->rows[0]->cohost_state === 'blocked', 'A refused recovery must persist the block on the same row.');

    // A reference created before this repair keeps the same Calendar event and receives a new
    // app-owned Meet space so the Teacher can be verified as COHOST.
    $repoLegacy = new GoogleWorkspaceRepository();
    $repoLegacy->reference = (object) array(
        'id' => 1, 'classroom_id' => 9, 'state' => 'active', 'active_slot' => 1,
        'references' => array(
            'provider_object_reference' => 'event9',
            'join_uri_reference' => 'https://meet.google.com/old-meet-xyz',
        ),
    );
    $apiLegacy = new GoogleWorkspaceApiClient();
    $apiLegacy->legacyReplacement = true;
    $serviceLegacy = new GoogleWorkspaceClassroomService($repoLegacy, $apiLegacy, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService());
    $legacyRecovered = $serviceLegacy->ensureForBooking(9);
    $assert(($legacyRecovered['state'] ?? '') === 'ready' && ($legacyRecovered['cohost_state'] ?? '') === 'verified', 'A legacy Calendar-created space must recover with verified COHOST membership.');
    $assert($repoLegacy->inserted === 0 && count($repoLegacy->rows) === 1, 'Legacy recovery must not create a second classroom row.');
    $assert((string) $repoLegacy->rows[0]->classroom_state === 'ready' && (string) $repoLegacy->rows[0]->cohost_state === 'verified', 'Legacy recovery must preserve the row and clear its block after verification.');
    $assert(count(array_filter($apiLegacy->calls, static fn(array $call): bool => ($call[0] ?? '') === 'createSpace')) === 1, 'Legacy recovery must create exactly one replacement app space.');
    $assert(count(array_filter($apiLegacy->calls, static fn(array $call): bool => ($call[0] ?? '') === 'updateCalendarEvent')) === 1, 'Legacy recovery must patch the existing event exactly once.');

    // Cancelled history is never revived.
    $repo3 = new GoogleWorkspaceRepository();
    $repo3->rows[0]->classroom_state = 'cancelled';
    $repo3->rows[0]->cohost_state = 'pending';
    $service3 = new GoogleWorkspaceClassroomService($repo3, new GoogleWorkspaceApiClient(), new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService());
    $historyRejected = false;
    try { $service3->ensureForBooking(9); }
    catch (InvalidArgumentException $error) { $historyRejected = $error->getMessage() === 'meet_classroom_history_not_retryable'; }
    $assert($historyRejected && $repo3->inserted === 0, 'Cancelled classroom history must never be revived.');

    // A space-lookup refusal is persisted against the same row and never retried as unknown.
    $repo4 = new GoogleWorkspaceRepository();
    $api4 = new GoogleWorkspaceApiClient();
    $api4->spaceStatus = 403;
    $api4->spaceErrorClass = 'permission_denied';
    $service4 = new GoogleWorkspaceClassroomService($repo4, $api4, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService());
    $lookupRefused = false;
    try { $service4->ensureForBooking(9); }
    catch (RuntimeException $error) { $lookupRefused = $error->getMessage() === 'meet_space_lookup_refused'; }
    $assert($lookupRefused, 'A permanent space-lookup refusal must be classified as terminal.');
    $assert($repo4->inserted === 0 && count($repo4->rows) === 1, 'A space-lookup refusal must not duplicate the classroom row.');
    $assert((string) $repo4->rows[0]->classroom_state === 'blocked' && (string) $repo4->rows[0]->failure_reason_code === 'meet_space_lookup_refused', 'A space-lookup refusal must persist its exact failure on the same row.');


    // A transient space lookup below the bound persists and throws retryable.
    $repo5 = new GoogleWorkspaceRepository();
    $repo5->rows[0]->classroom_state = 'provisioning';
    $repo5->rows[0]->cohost_state = 'retryable';
    $repo5->rows[0]->active_slot = 1;
    $repo5->rows[0]->cohost_attempt_count = 5;
    $repo5->rows[0]->failure_reason_code = 'meet_space_lookup_retryable';
    $api5 = new GoogleWorkspaceApiClient();
    $api5->spaceStatus = 500;
    $service5 = new GoogleWorkspaceClassroomService($repo5, $api5, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService());
    $retryableLookup = false;
    try { $service5->ensureForBooking(9); }
    catch (RuntimeException $error) { $retryableLookup = $error->getMessage() === 'meet_space_lookup_retryable'; }
    $assert($retryableLookup, 'A transient space lookup below the bound must remain retryable.');
    $assert((int) $repo5->rows[0]->cohost_attempt_count === 6 && (string) $repo5->rows[0]->classroom_state === 'provisioning' && (int) $repo5->rows[0]->active_slot === 1, 'Below the bound the same row must remain active and provisioning.');
    $assert($repo5->inserted === 0 && $api5->calls === array(array('getSpace', 'spaces/abc-defg-hij')), 'A transient lookup must not create another row or provider object.');

    // At the final allowed attempt the persisted state and thrown code must both be terminal.
    $repo6 = new GoogleWorkspaceRepository();
    $repo6->rows[0]->classroom_state = 'provisioning';
    $repo6->rows[0]->cohost_state = 'retryable';
    $repo6->rows[0]->active_slot = 1;
    $repo6->rows[0]->cohost_attempt_count = 7;
    $repo6->rows[0]->failure_reason_code = 'meet_space_lookup_retryable';
    $api6 = new GoogleWorkspaceApiClient();
    $api6->spaceStatus = 500;
    $service6 = new GoogleWorkspaceClassroomService($repo6, $api6, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), new RecordingDecisionAuthorityService());
    $terminalLookup = false;
    try { $service6->ensureForBooking(9); }
    catch (RuntimeException $error) { $terminalLookup = $error->getMessage() === 'meet_space_lookup_refused'; }
    $assert($terminalLookup, 'At the final attempt the thrown code must be terminal, matching the persisted state.');
    $assert((int) $repo6->rows[0]->cohost_attempt_count === 8 && (string) $repo6->rows[0]->classroom_state === 'blocked' && $repo6->rows[0]->active_slot === null, 'At the bound the same row must become blocked and inactive.');
    $assert((string) $repo6->rows[0]->failure_reason_code === 'meet_space_lookup_refused', 'At the bound the persisted failure must be terminal.');
    $assert($repo6->inserted === 0 && $api6->calls === array(array('getSpace', 'spaces/abc-defg-hij')), 'A terminal lookup must not create another row, event, space or reference.');

    echo "Google Meet booking recovery unit passed\n";
}
