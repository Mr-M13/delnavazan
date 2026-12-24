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
        public function createSpace(): array { $this->calls[] = array('createSpace'); return array('status' => 200, 'body' => array('name' => 'spaces/abc-defg-hij', 'meetingUri' => 'https://meet.google.com/abc-defg-hij', 'meetingCode' => 'abc-defg-hij')); }
        public function getSpace(string $code): array { $this->calls[] = array('getSpace', $code); return array('status' => $this->spaceStatus, 'body' => $this->spaceStatus >= 200 && $this->spaceStatus < 300 ? array('name' => 'spaces/abc-defg-hij', 'meetingUri' => 'https://meet.google.com/abc-defg-hij') : array(), 'error_class' => $this->spaceErrorClass); }
        public function createMember(string $space,string $email,string $role='COHOST'): array {
            $this->calls[] = array('createMember', $space, $email, $role);
            return array('status' => $this->memberStatus, 'body' => array(), 'error_class' => $this->memberErrorClass);
        }
        public function listMembers(string $space): array {
            $this->calls[] = array('listMembers', $space);
            if ($this->memberStatus < 200 || $this->memberStatus >= 300) return array('status' => $this->memberStatus, 'body' => array(), 'error_class' => $this->memberErrorClass);
            return array('status' => 200, 'body' => array('members' => array(array('email' => 'teacher@example.test', 'role' => 'COHOST'))));
        }
        public function patchSpace(string $space,array $config,?string $mask=null): array { $this->calls[] = array('patchSpace', $space); return array('status' => $this->patchStatus, 'body' => array(), 'error_class' => $this->patchErrorClass); }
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

    // A converged disabled classroom short-circuits deterministically even after the hourly guard
    // expires: the wall-clock evaluation timestamp must not invalidate the stored digest.
    $api->calls = array();
    $sync = $service->syncRecordingConfiguration(9);
    $assert(($sync['reason'] ?? '') === 'already_disabled' && $api->calls === array(), 'A converged classroom must not call the provider again.');
    $repo->rows[0]->recording_consent_at = gmdate('Y-m-d H:i:s', time() - 86400);
    $stale = $service->syncRecordingConfiguration(9);
    $assert(($stale['reason'] ?? '') === 'already_disabled' && $api->calls === array(), 'A stale evaluation timestamp must not defeat the already-disabled short-circuit or call the provider.');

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
