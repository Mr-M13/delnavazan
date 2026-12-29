<?php
/**
 * Focused proof for the Calendar-created-space co-host repair.
 *
 * The Meet REST API's meetings.space.created scope only manages spaces created by the app. These
 * tests prove that new provisioning creates the app space first, attaches that exact space to the
 * Calendar event through conferenceData.entryPoints, verifies the COHOST member, and never falls
 * back to a Calendar-created space or a second meeting.
 */
namespace Delnavazan\Platform\Core\Application {
    final class ProviderReferenceVault {
        public function open(string $kind, int $mappingId, object|array $row): array { return (array) ($row->references ?? array()); }
        public function seal(string $kind, int $mappingId, array $references): array { return array('references' => $references); }
    }
    final class RecordingDecisionAuthorityService {
        public bool $eligible = false;
        public function lessonRecordingEligibility(int $lessonId): array {
            return array('eligible' => $this->eligible, 'reason' => $this->eligible ? 'recording_consent_current' : 'booking_recording_not_configured', 'evaluated_at' => gmdate('Y-m-d H:i:s'));
        }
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

    final class MeetOrganizerAuthority {
        public const TEST_BINDING = 'meet-organizer-authority:AAAAAAAAAAAAAAAAAAAAAAAAAA:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        public const DIFFERENT_BINDING = 'meet-organizer-authority:BBBBBBBBBBBBBBBBBBBBBBBBBB:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        public function __construct($repository = null) {}
        public function currentBinding(): array {
            // Deliberately different from the create response provenance: provisioning must seal the
            // credential that created the space, never a later active-connection lookup.
            return array('ok' => true, 'binding_reference' => self::DIFFERENT_BINDING, 'binding_digest' => hash('sha256', self::DIFFERENT_BINDING));
        }
    }

    final class GoogleWorkspaceApiClient {
        public array $calls = array();
        public array $calendarBodies = array();
        public array $rescheduleBodies = array();
        public int $createSpaceStatus = 200;
        public int $spaceStatus = 200;
        public string $spaceName = 'spaces/AppSpace_123';
        public ?string $getSpaceName = null;
        public string $meetingCode = 'abc-defg-hij';
        public int $calendarStatus = 200;
        public int $calendarUpdateStatus = 200;
        public ?array $existingEvent = null;
        public int $memberStatus = 200;
        public string $memberErrorClass = 'permission_denied';
        public int $configStatus = 200;
        public array $members = array();

        public ?string $organizerBindingReference = MeetOrganizerAuthority::TEST_BINDING;
        public function createSpace(): array {
            $this->calls[] = array('createSpace');
            return array('status' => $this->createSpaceStatus, 'body' => $this->createSpaceStatus >= 200 && $this->createSpaceStatus < 300 ? array(
                'name' => $this->spaceName,
                'meetingUri' => 'https://meet.google.com/' . $this->meetingCode,
                'meetingCode' => $this->meetingCode,
            ) : array(), 'error_class' => $this->createSpaceStatus >= 200 && $this->createSpaceStatus < 300 ? null : 'permission_denied', 'organizer_binding_reference' => $this->organizerBindingReference);
        }
        public function getSpace(string $spaceOrCode): array {
            $this->calls[] = array('getSpace', $spaceOrCode);
            return array('status' => $this->spaceStatus, 'body' => $this->spaceStatus >= 200 && $this->spaceStatus < 300 ? array(
                'name' => $this->getSpaceName ?? $this->spaceName,
                'meetingUri' => 'https://meet.google.com/' . $this->meetingCode,
                'meetingCode' => $this->meetingCode,
                'config' => array('artifactConfig' => array(
                    'recordingConfig' => array('autoRecordingGeneration' => 'OFF'),
                    'transcriptionConfig' => array('autoTranscriptionGeneration' => 'OFF'),
                )),
            ) : array(), 'error_class' => $this->spaceStatus >= 200 && $this->spaceStatus < 300 ? null : 'permission_denied');
        }
        public function createCalendarEvent(array $event): array {
            $this->calls[] = array('createCalendarEvent', $event);
            $this->calendarBodies[] = $event;
            if ($this->calendarStatus >= 200 && $this->calendarStatus < 300) {
                return array('status' => $this->calendarStatus, 'body' => $this->eventBody($event), 'error_class' => null);
            }
            return array('status' => $this->calendarStatus, 'body' => array(), 'error_class' => $this->calendarStatus === 409 ? 'duplicate' : 'backend_error');
        }
        public function getCalendarEvent(string $eventId): array {
            $this->calls[] = array('getCalendarEvent', $eventId);
            if ($this->existingEvent !== null) return array('status' => 200, 'body' => $this->existingEvent, 'error_class' => null);
            $body = $this->calendarBodies[0] ?? array('id' => $eventId);
            return array('status' => 200, 'body' => $this->eventBody($body), 'error_class' => null);
        }
        public function updateCalendarEvent(string $eventId, array $event): array {
            $this->calls[] = array('updateCalendarEvent', $eventId, $event);
            $this->rescheduleBodies[] = $event;
            if ($this->calendarUpdateStatus < 200 || $this->calendarUpdateStatus >= 300) {
                return array('status' => $this->calendarUpdateStatus, 'body' => array(), 'error_class' => 'backend_error');
            }
            $this->existingEvent = $this->eventBody($event + array('id' => $eventId));
            return array('status' => $this->calendarUpdateStatus, 'body' => $this->existingEvent, 'error_class' => null);
        }
        public function cancelCalendarEvent(string $eventId): array {
            $this->calls[] = array('cancelCalendarEvent', $eventId);
            return array('status' => 200, 'body' => array(), 'error_class' => null);
        }
        public function patchSpace(string $space, array $config, ?string $mask = null): array {
            $this->calls[] = array('patchSpace', $space, $config, $mask);
            return array('status' => $this->configStatus, 'body' => array(), 'error_class' => $this->configStatus >= 200 && $this->configStatus < 300 ? null : 'backend_error');
        }
        public function createMember(string $space, string $email, string $role = 'COHOST'): array {
            $this->calls[] = array('createMember', $space, $email, $role);
            if ($this->memberStatus >= 200 && $this->memberStatus < 300) $this->members[] = array('email' => $email, 'role' => $role, 'name' => $space . '/members/1');
            return array('status' => $this->memberStatus, 'body' => array(), 'error_class' => $this->memberStatus >= 200 && $this->memberStatus < 300 ? null : $this->memberErrorClass);
        }
        public function listMembers(string $space): array {
            $this->calls[] = array('listMembers', $space);
            if ($this->memberStatus < 200 || $this->memberStatus >= 300) return array('status' => $this->memberStatus, 'body' => array(), 'error_class' => $this->memberErrorClass);
            return array('status' => 200, 'body' => array('members' => $this->members), 'error_class' => null);
        }
        public function deleteMember(string $memberName): array {
            $this->calls[] = array('deleteMember', $memberName);
            return array('status' => 200, 'body' => array(), 'error_class' => null);
        }
        public function endActiveConference(string $spaceName): array {
            $this->calls[] = array('endActiveConference', $spaceName);
            return array('status' => 200, 'body' => array(), 'error_class' => null);
        }
        private function eventBody(array $event): array {
            $body = $event;
            $body['id'] = (string) ($event['id'] ?? 'event-default');
            $body['conferenceData'] = array(
                'conferenceId' => $this->meetingCode,
                'conferenceSolution' => array('key' => array('type' => 'hangoutsMeet')),
                'entryPoints' => array(array('entryPointType' => 'video', 'uri' => 'https://meet.google.com/' . $this->meetingCode)),
            );
            $body['hangoutLink'] = 'https://meet.google.com/' . $this->meetingCode;
            return $body;
        }
    }

    final class GoogleWorkspaceRepository {
        public array $rows = array();
        public ?object $referenceRow = null;
        public array $updates = array();
        public array $events = array();
        public array $alerts = array();
        public bool $confirmationConfirmed = false;
        public int $nextId = 100;

        public function __construct(array $rows = array()) { $this->rows = $rows; }

        public function bookingConfirmation(int $id, bool $lock = false): ?object {
            return (object) array(
                'id' => $id, 'uid' => 'CONFIRM-' . $id, 'booking_request_id' => $id, 'teacher_id' => 10,
                'state' => $this->confirmationConfirmed ? 'confirmed' : 'pending_projection', 'version' => 5,
                'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 3600), 'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 5400),
                'schedule_timezone' => 'Asia/Tehran', 'teacher_email' => 'teacher@example.test',
                'student_email' => 'student@example.test', 'teacher_name' => 'Teacher', 'student_name' => 'Student',
            );
        }
        public function activeClassroomForBooking(int $confirmationId, bool $lock = false): ?object {
            foreach ($this->rows as $row) if ((int) ($row->booking_confirmation_id ?? 0) === $confirmationId && (int) ($row->active_slot ?? 0) === 1) return $row;
            return null;
        }
        public function activeClassroomForTestSession(int $testSessionId, bool $lock = false): ?object {
            foreach ($this->rows as $row) if ((int) ($row->test_session_id ?? 0) === $testSessionId && (int) ($row->active_slot ?? 0) === 1) return $row;
            return null;
        }
        public function latestClassroomForBooking(int $confirmationId): ?object {
            $found = null;
            foreach ($this->rows as $row) if ((int) ($row->booking_confirmation_id ?? 0) === $confirmationId) $found = $row;
            return $found;
        }
        public function classroom(int $id, bool $lock = false): ?object {
            foreach ($this->rows as $row) if ((int) $row->id === $id) return $row;
            return null;
        }
        public function insertClassroom(array $data): int {
            $id = $this->nextId++;
            $row = (object) array_merge(array(
                'id' => $id, 'uid' => 'CLASS-' . $id, 'lesson_id' => null, 'schedule_version_id' => null,
                'booking_confirmation_id' => null, 'classroom_state' => 'provisioning', 'cohost_state' => 'pending',
                'failure_reason_code' => null, 'cohost_error_code' => null, 'cohost_error_detail' => null,
                'cohost_attempt_count' => 0, 'cohost_next_attempt_at' => null, 'cohost_exception_state' => null,
                'cohost_exception_approved_by' => null, 'cohost_exception_approved_at' => null, 'cohost_exception_reason' => null,
                'active_slot' => 1, 'version' => 1, 'recording_state' => 'disabled', 'last_provider_response_code' => null,
                'space_name' => null,
            ), $data);
            $this->rows[] = $row;
            return $id;
        }
        public function updateClassroom(int $id, array $data, array $where): int {
            foreach ($this->rows as $row) {
                if ((int) $row->id !== $id) continue;
                foreach ($data as $key => $value) $row->{$key} = $value;
                $this->updates[] = $data;
                return 1;
            }
            return 0;
        }
        public function reference(int $classroomId, bool $lock = false): ?object { return $this->referenceRow; }
        public function insertReference(array $data): int {
            $this->referenceRow = (object) array(
                'id' => 1, 'classroom_id' => (int) ($data['classroom_id'] ?? 0), 'state' => 'active', 'active_slot' => 1,
                'references' => $data['references'] ?? array(),
            );
            return 1;
        }
        public function retireReference(int $id, int $actor, string $now): int { $this->referenceRow = null; return 1; }
        public function insertEvent(array $data): int { $this->events[] = $data; return 1; }
        public function openAlert(int $classroomId, string $code): ?object { return null; }
        public function insertAlert(array $data): int { $this->alerts[] = $data; return 1; }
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
    $service = static function (GoogleWorkspaceRepository $repo, GoogleWorkspaceApiClient $api, ?RecordingDecisionAuthorityService $recording = null): GoogleWorkspaceClassroomService {
        return new GoogleWorkspaceClassroomService($repo, $api, new GoogleWorkspaceOAuthService(), new ProviderReferenceVault(), $recording ?? new RecordingDecisionAuthorityService());
    };
    $count = static function (array $calls, string $name): int {
        return count(array_filter($calls, static fn(array $call): bool => ($call[0] ?? '') === $name));
    };
    $blockedRow = static function (bool $appOwned): object {
        return (object) array(
            'id' => 9, 'uid' => 'CLASS-9', 'booking_confirmation_id' => 9, 'lesson_id' => 1,
            'classroom_state' => 'blocked', 'cohost_state' => 'blocked',
            'failure_reason_code' => 'meet_cohost_assignment_blocked', 'cohost_error_code' => 'meet_cohost_assignment_refused',
            'cohost_error_detail' => null, 'cohost_attempt_count' => 6, 'cohost_next_attempt_at' => null,
            'cohost_exception_state' => null, 'cohost_exception_approved_by' => null, 'cohost_exception_approved_at' => null,
            'cohost_exception_reason' => null, 'active_slot' => null, 'version' => 3, 'recording_state' => 'disabled',
            'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 3600), 'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 5400),
            'schedule_timezone' => 'Asia/Tehran', 'last_provider_response_code' => 403, 'space_name' => $appOwned ? 'spaces/AppSpace_123' : 'spaces/CalendarSpace_123',
        );
    };
    $readyReference = static function (bool $appOwned): object {
        $refs = array(
            'provider_object_reference' => 'event9',
            'join_uri_reference' => $appOwned ? 'https://meet.google.com/abc-defg-hij' : 'https://meet.google.com/old-meet-xyz',
        );
        if ($appOwned) {
            $refs['space_name'] = 'spaces/AppSpace_123';
            $refs['space_origin'] = 'app';
            $refs['space_organizer'] = 'classroom@delnavazan.com';
        }
        return (object) array('id' => 1, 'classroom_id' => 9, 'state' => 'active', 'active_slot' => 1, 'references' => $refs);
    };

    // 1. New booking: create the app space, attach the exact space, configure moderation, verify COHOST.
    $repo = new GoogleWorkspaceRepository();
    $api = new GoogleWorkspaceApiClient();
    $result = $service($repo, $api)->ensureForBooking(9);
    $assert(($result['state'] ?? '') === 'ready' && ($result['cohost_state'] ?? '') === 'verified', 'A supported app-space booking must reach verified readiness.');
    $assert($count($api->calls, 'createSpace') === 1, 'New provisioning must create exactly one app-owned Meet space.');
    $assert($count($api->calls, 'createCalendarEvent') === 1, 'New provisioning must create exactly one Calendar event.');
    $body = $api->calendarBodies[0];
    $assert(!isset($body['conferenceData']['createRequest']), 'New provisioning must not ask Calendar to create a second conference.');
    $assert(($body['conferenceData']['conferenceId'] ?? '') === 'abc-defg-hij', 'The Calendar event must carry the app space meeting code.');
    $assert(($body['conferenceData']['conferenceSolution']['key']['type'] ?? '') === 'hangoutsMeet', 'The Calendar event must use the Meet conference solution.');
    $assert(($body['conferenceData']['entryPoints'][0]['uri'] ?? '') === 'https://meet.google.com/abc-defg-hij', 'The Calendar event must attach the app space join URI.');
    $assert(isset($body['attendees']) && count($body['attendees']) === 1 && ($body['attendees'][0]['email'] ?? '') === 'teacher@example.test', 'The Calendar event must invite only the Teacher so a non-recorded class can open without the organizer; the Student stays out of the calendar.');
    $memberCall = null;
    foreach ($api->calls as $call) if (($call[0] ?? '') === 'createMember') $memberCall = $call;
    $assert($memberCall !== null && $memberCall[1] === 'spaces/AppSpace_123' && $memberCall[2] === 'teacher@example.test' && $memberCall[3] === 'COHOST', 'The teacher must be assigned COHOST on the exact app space resource name.');
    $assert($memberCall[1] !== 'spaces/abc-defg-hij', 'Member operations must never use the meeting-code alias.');
    $patchIndex = null; $memberIndex = null;
    foreach ($api->calls as $index => $call) {
        if (($call[0] ?? '') === 'patchSpace') $patchIndex = $index;
        if (($call[0] ?? '') === 'createMember') $memberIndex = $index;
    }
    $assert($patchIndex !== null && $memberIndex !== null && $patchIndex < $memberIndex, 'Moderation and access must be configured before COHOST assignment.');
    $patch = $api->calls[$patchIndex];
    $assert(($patch[2]['config']['moderation'] ?? '') === \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomRule::moderation(), 'Moderation must come from the documented rule, not an inline value.');
    $assert(($patch[2]['config']['artifactConfig']['recordingConfig']['autoRecordingGeneration'] ?? '') === 'OFF', 'Automated Meet recording must remain forcibly OFF under consent containment.');
    $refs = $repo->referenceRow->references;
    $assert(($refs['space_origin'] ?? '') === 'app' && ($refs['space_name'] ?? '') === 'spaces/AppSpace_123', 'The sealed reference must record the app-owned exact space.');
    $assert(($refs['space_organizer'] ?? '') === 'classroom@delnavazan.com', 'The sealed reference must bind the organizer identity.');
    $assert(($refs['space_organizer_binding'] ?? '') === \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority::TEST_BINDING, 'The sealed reference must record the organizer connection binding from the successful create response, never a later active-connection lookup.');
    $assert(($refs['provider_object_reference'] ?? '') !== '' && ($refs['join_uri_reference'] ?? '') !== '', 'The full reference must be sealed only after the Calendar event exists.');

    // 2. Duplicate run converges without another provider mutation.
    $api->calls = array();
    $again = $service($repo, $api)->ensureForBooking(9);
    $assert(!empty($again['idempotent']), 'A second ensure must be idempotent.');
    $assert($api->calls === array(), 'A ready classroom must not call the provider again.');

    // 3. Transient member failure retries on the same event/space.
    $repoRetry = new GoogleWorkspaceRepository();
    $apiRetry = new GoogleWorkspaceApiClient();
    $apiRetry->memberStatus = 503;
    $apiRetry->memberErrorClass = 'backend_error';
    $retryable = false;
    try { $service($repoRetry, $apiRetry)->ensureForBooking(9); }
    catch (RuntimeException $error) { $retryable = $error->getMessage() === 'meet_cohost_assignment_retryable'; }
    $assert($retryable, 'A transient member failure must remain retryable.');
    $assert((string) $repoRetry->rows[0]->classroom_state === 'provisioning' && (string) $repoRetry->rows[0]->cohost_state === 'retryable', 'A transient member failure must persist retryable state.');
    $apiRetry->memberStatus = 200;
    $apiRetry->calls = array();
    $recovered = $service($repoRetry, $apiRetry)->ensureForBooking(9);
    $assert(($recovered['state'] ?? '') === 'ready', 'The retry must converge to ready.');
    $assert($count($apiRetry->calls, 'createSpace') === 0 && $count($apiRetry->calls, 'createCalendarEvent') === 0, 'A retry must not create another space or Calendar event.');
    $assert($count($apiRetry->calls, 'createMember') === 1, 'A retry must assign the co-host on the existing space.');

    // 4. Permanent 403 refuses closed and is not retried automatically.
    $repo403 = new GoogleWorkspaceRepository();
    $api403 = new GoogleWorkspaceApiClient();
    $api403->memberStatus = 403;
    $blocked = false;
    try { $service($repo403, $api403)->ensureForBooking(9); }
    catch (RuntimeException $error) { $blocked = $error->getMessage() === 'meet_cohost_assignment_blocked'; }
    $assert($blocked, 'A permanent member 403 must block readiness.');
    $assert((string) $repo403->rows[0]->classroom_state === 'blocked' && (string) $repo403->rows[0]->cohost_state === 'blocked', 'A permanent 403 must persist a blocked co-host state.');
    $assert((string) $repo403->rows[0]->failure_reason_code === 'meet_cohost_assignment_blocked', 'The permanent block must use the terminal co-host code.');
    $assert((int) $repo403->rows[0]->last_provider_response_code === 403, 'The exact provider status must be preserved.');
    $assert((string) $repo403->rows[0]->cohost_error_code === 'meet_cohost_assignment_refused', 'The provider refusal reason must be preserved.');
    $api403->calls = array();
    $stillBlocked = false;
    try { $service($repo403, $api403)->ensureForBooking(9); }
    catch (RuntimeException $error) { $stillBlocked = $error->getMessage() === 'meet_cohost_assignment_blocked'; }
    $assert($stillBlocked, 'An explicit recovery attempt must remain blocked when Google still refuses.');
    $assert($count($api403->calls, 'createSpace') === 0 && $count($api403->calls, 'createCalendarEvent') === 0, 'A refused recovery must reuse the existing space and event.');
    $assert($count($api403->calls, 'createMember') === 1, 'A refused recovery must retry only the exact membership decision.');

    // 5. A Calendar 409 converges on the same deterministic event when the conference matches.
    $repo409 = new GoogleWorkspaceRepository();
    $api409 = new GoogleWorkspaceApiClient();
    $api409->calendarStatus = 409;
    $eventId = \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomRule::eventId('booking:9');
    $api409->existingEvent = array(
        'id' => $eventId,
        'conferenceData' => array(
            'conferenceId' => 'abc-defg-hij',
            'conferenceSolution' => array('key' => array('type' => 'hangoutsMeet')),
            'entryPoints' => array(array('entryPointType' => 'video', 'uri' => 'https://meet.google.com/abc-defg-hij')),
        ),
        'hangoutLink' => 'https://meet.google.com/abc-defg-hij',
    );
    $converged = $service($repo409, $api409)->ensureForBooking(9);
    $assert(($converged['state'] ?? '') === 'ready' && ($converged['provider_object_reference'] ?? '') === $eventId, 'A 409 must converge on the existing deterministic event.');
    $assert($count($api409->calls, 'createCalendarEvent') === 1 && $count($api409->calls, 'getCalendarEvent') === 1, 'A 409 must re-read the exact event, not create another.');
    $assert($count($api409->calls, 'createSpace') === 1, 'The app space must still be created exactly once.');

    // 6. A 409 with a different conference is a permanent identity conflict, never silent substitution.
    $repoMismatch = new GoogleWorkspaceRepository();
    $apiMismatch = new GoogleWorkspaceApiClient();
    $apiMismatch->calendarStatus = 409;
    $apiMismatch->existingEvent = array('id' => $eventId, 'conferenceData' => array('conferenceId' => 'zzz-yyyy-xxx'));
    $mismatch = false;
    try { $service($repoMismatch, $apiMismatch)->ensureForBooking(9); }
    catch (RuntimeException $error) { $mismatch = $error->getMessage() === 'meet_calendar_conference_mismatch'; }
    $assert($mismatch, 'A conflicting existing conference must fail closed.');
    $pendingRefs = $repoMismatch->referenceRow?->references ?? array();
    $assert(($pendingRefs['provider_object_reference'] ?? '') === '' && $count($apiMismatch->calls, 'createMember') === 0, 'A conference conflict must not seal a Calendar reference or assign a co-host.');

    // 7. A wrong space resource name is an identity failure before any member mutation.
    $repoIdentity = new GoogleWorkspaceRepository();
    $apiIdentity = new GoogleWorkspaceApiClient();
    $apiIdentity->getSpaceName = 'spaces/OtherSpace_999';
    $identity = false;
    try { $service($repoIdentity, $apiIdentity)->ensureForBooking(9); }
    catch (RuntimeException $error) { $identity = $error->getMessage() === 'meet_space_identity_mismatch'; }
    $assert($identity, 'A different space resource name must fail closed.');
    $assert($count($apiIdentity->calls, 'createMember') === 0, 'A space identity mismatch must not assign a co-host.');

    // 8. Blocked app-owned booking recovers in place on the same row, event and space.
    $repoRecover = new GoogleWorkspaceRepository(array($blockedRow(true)));
    $repoRecover->referenceRow = $readyReference(true);
    $apiRecover = new GoogleWorkspaceApiClient();
    $recovered = $service($repoRecover, $apiRecover)->ensureForBooking(9);
    $assert(($recovered['state'] ?? '') === 'ready' && (int) $recovered['classroom_id'] === 9, 'An app-owned blocked booking must recover on the same row.');
    $assert($count($apiRecover->calls, 'createSpace') === 0 && $count($apiRecover->calls, 'createCalendarEvent') === 0, 'Blocked recovery must reuse the existing space and event.');
    $assert($count($apiRecover->calls, 'createMember') === 1, 'Blocked recovery must verify COHOST membership again.');
    $assert($repoRecover->rows[0]->failure_reason_code === null && (string) $repoRecover->rows[0]->cohost_state === 'verified', 'Recovery must clear the block only after provider verification.');

    // 8b. Pre-change ready reference without durable ownership preserves join access, never backfills
    // from the current grant, and clearly routes attendance to manual review.
    $repoLegacyReady = new GoogleWorkspaceRepository(array((object) array_merge((array) $blockedRow(true), array(
        'id' => 9, 'booking_confirmation_id' => 9, 'classroom_state' => 'ready', 'cohost_state' => 'verified',
        'active_slot' => 1, 'failure_reason_code' => null, 'space_name' => 'spaces/AppSpace_123',
    ))));
    $repoLegacyReady->referenceRow = $readyReference(true);
    $apiLegacyReady = new GoogleWorkspaceApiClient();
    $legacyReady = $service($repoLegacyReady, $apiLegacyReady)->ensureForBooking(9);
    $assert(($legacyReady['state'] ?? '') === 'ready' && !empty($legacyReady['idempotent']), 'A pre-change ready reference must keep reporting ready.');
    $assert(($legacyReady['join_uri_reference'] ?? '') === 'https://meet.google.com/abc-defg-hij', 'A pre-change ready reference must preserve its exact join URI.');
    $assert(($legacyReady['attendance_authority'] ?? '') === 'manual_review_required' && ($legacyReady['attendance_reason'] ?? '') === 'organizer_space_ownership_unverified', 'A pre-change unbound reference must route attendance to manual review.');
    $assert($apiLegacyReady->calls === array(), 'A pre-change ready reference must not call the provider or backfill from the current grant.');
    $assert(!isset($repoLegacyReady->referenceRow->references['space_organizer_binding']), 'A pre-change ready reference must remain unbound without current-grant backfill.');
    $assert(!empty($repoLegacyReady->alerts) && ($repoLegacyReady->alerts[0]['alert_code'] ?? '') === 'attendance_liaison_unresolved' && ($repoLegacyReady->alerts[0]['detail_code'] ?? '') === 'organizer_space_ownership_unverified' && str_contains((string) ($repoLegacyReady->alerts[0]['detail_text'] ?? ''), 'Attendance review'), 'A pre-change ready reference must raise explicit manual-review guidance.');

    // 8c. A ready A-owned room under current organizer B preserves join access but reports recorded
    // space ownership separately from attendance authority (never verified from binding presence alone).
    $repoReadyA = new GoogleWorkspaceRepository(array((object) array_merge((array) $blockedRow(true), array(
        'id' => 9, 'booking_confirmation_id' => 9, 'classroom_state' => 'ready', 'cohost_state' => 'verified',
        'active_slot' => 1, 'failure_reason_code' => null, 'space_name' => 'spaces/AppSpace_123',
    ))));
    $readyARef = $readyReference(true);
    $readyARef->references['space_organizer_binding'] = \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority::TEST_BINDING;
    $repoReadyA->referenceRow = $readyARef;
    $apiReadyA = new GoogleWorkspaceApiClient();
    $readyAResult = $service($repoReadyA, $apiReadyA)->ensureForBooking(9);
    $assert(($readyAResult['state'] ?? '') === 'ready' && !empty($readyAResult['idempotent']) && ($readyAResult['join_uri_reference'] ?? '') === 'https://meet.google.com/abc-defg-hij', 'A ready A-owned room under current organizer B must preserve join access.');
    $assert(($readyAResult['space_ownership'] ?? '') === 'recorded' && ($readyAResult['attendance_authority'] ?? '') === 'not_assessed' && ($readyAResult['attendance_authority'] ?? '') !== 'verified', 'Provisioning/readiness must report recorded ownership separately from occurrence attendance authority.');
    $assert($apiReadyA->calls === array(), 'A ready A-owned room under B must not call the provider.');

    // 9. Historical Calendar-created bookings keep the event/invitation while replacing the space.
    $repoLegacy = new GoogleWorkspaceRepository(array($blockedRow(false)));
    $repoLegacy->referenceRow = $readyReference(false);
    $apiLegacy = new GoogleWorkspaceApiClient();
    $apiLegacy->existingEvent = array(
        'id' => 'event9',
        'conferenceData' => array('conferenceId' => 'old-meet-xyz'),
        'hangoutLink' => 'https://meet.google.com/old-meet-xyz',
    );
    $legacy = $service($repoLegacy, $apiLegacy)->ensureForBooking(9);
    $assert(($legacy['state'] ?? '') === 'ready' && ($legacy['cohost_state'] ?? '') === 'verified', 'A historical Calendar-created classroom must recover to verified readiness.');
    $assert($count($apiLegacy->calls, 'createSpace') === 1, 'Legacy recovery must create exactly one app-owned replacement space.');
    $assert($count($apiLegacy->calls, 'createCalendarEvent') === 0, 'Legacy recovery must preserve the existing Calendar event.');
    $assert($count($apiLegacy->calls, 'updateCalendarEvent') === 1, 'Legacy recovery must patch the existing Calendar event once.');
    $legacyPatch = array_values(array_filter($apiLegacy->calls, static fn(array $call): bool => ($call[0] ?? '') === 'updateCalendarEvent'))[0];
    $assert(($legacyPatch[1] ?? '') === 'event9', 'Legacy recovery must retain the exact Calendar event id.');
    $assert(($legacyPatch[2]['conferenceData']['conferenceId'] ?? '') === 'abc-defg-hij', 'Legacy recovery must attach the replacement app-space conference.');
    $assert($count($apiLegacy->calls, 'createMember') === 1, 'Legacy recovery must assign and verify the Teacher as COHOST.');
    $legacyRefs = $repoLegacy->referenceRow?->references ?? array();
    $assert(($legacyRefs['provider_object_reference'] ?? '') === 'event9' && ($legacyRefs['space_origin'] ?? '') === 'app', 'Legacy recovery must seal the same event with app-owned space provenance.');
    $assert(($legacyRefs['space_organizer_binding'] ?? '') === \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority::TEST_BINDING, 'Legacy recovery must record durable organizer ownership on the replacement app space.');

    // 10. A transient Calendar replacement failure resumes the same event and app space.
    $repoLegacyRetry = new GoogleWorkspaceRepository(array($blockedRow(false)));
    $repoLegacyRetry->referenceRow = $readyReference(false);
    $apiLegacyRetry = new GoogleWorkspaceApiClient();
    $apiLegacyRetry->existingEvent = array(
        'id' => 'event9',
        'conferenceData' => array('conferenceId' => 'old-meet-xyz'),
        'hangoutLink' => 'https://meet.google.com/old-meet-xyz',
    );
    $apiLegacyRetry->calendarUpdateStatus = 503;
    $legacyRetryable = false;
    try { $service($repoLegacyRetry, $apiLegacyRetry)->ensureForBooking(9); }
    catch (RuntimeException $error) { $legacyRetryable = $error->getMessage() === 'meet_calendar_projection_retryable'; }
    $assert($legacyRetryable, 'A transient legacy event replacement failure must remain retryable.');
    $pendingLegacyRefs = $repoLegacyRetry->referenceRow?->references ?? array();
    $assert(($pendingLegacyRefs['replacement_event_reference'] ?? '') === 'event9' && ($pendingLegacyRefs['space_origin'] ?? '') === 'app', 'The replacement event and app space must be durable before Calendar is patched.');
    $apiLegacyRetry->calendarUpdateStatus = 200;
    $apiLegacyRetry->calls = array();
    $legacyRecovered = $service($repoLegacyRetry, $apiLegacyRetry)->ensureForBooking(9);
    $assert(($legacyRecovered['state'] ?? '') === 'ready', 'A legacy replacement retry must converge to ready.');
    $assert($count($apiLegacyRetry->calls, 'createSpace') === 0 && $count($apiLegacyRetry->calls, 'createCalendarEvent') === 0, 'A legacy replacement retry must not create another space or event.');
    $assert($count($apiLegacyRetry->calls, 'updateCalendarEvent') === 1 && $count($apiLegacyRetry->calls, 'createMember') === 1, 'A legacy replacement retry must patch the same event and verify COHOST.');

    // 11. Recording eligibility still controls the app-space configuration.
    $recording = new RecordingDecisionAuthorityService();
    $recording->eligible = true;
    $repoRecording = new GoogleWorkspaceRepository(array((object) array_merge((array) $blockedRow(true), array(
        'id' => 9, 'classroom_state' => 'ready', 'cohost_state' => 'verified', 'active_slot' => 1,
        'failure_reason_code' => null, 'lesson_id' => 77,
    ))));
    $repoRecording->referenceRow = $readyReference(true);
    $apiRecording = new GoogleWorkspaceApiClient();
    $recordingResult = $service($repoRecording, $apiRecording, $recording)->syncRecordingConfiguration(9);
    $assert(!empty($recordingResult['updated']) && ($recordingResult['recording_state'] ?? '') === 'disabled', 'Production capture containment must keep recording disabled even when a fake decision service reports eligible.');
    $recordingPatch = null;
    foreach ($apiRecording->calls as $call) if (($call[0] ?? '') === 'patchSpace') $recordingPatch = $call;
    $assert($recordingPatch !== null && ($recordingPatch[2]['config']['artifactConfig']['recordingConfig']['autoRecordingGeneration'] ?? '') === 'OFF', 'Capture containment must keep auto-recording OFF.');
    $assert($recordingPatch[1] === 'spaces/AppSpace_123', 'Recording configuration must target the exact app space.');

    // 12. Reschedule and cancellation keep the same Calendar event and app space.
    $repoMove = new GoogleWorkspaceRepository(array((object) array_merge((array) $blockedRow(true), array(
        'id' => 9, 'classroom_state' => 'ready', 'cohost_state' => 'verified', 'active_slot' => 1,
        'failure_reason_code' => null, 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 3600),
        'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 5400),
    ))));
    $repoMove->referenceRow = $readyReference(true);
    $repoMove->confirmationConfirmed = true;
    $apiMove = new GoogleWorkspaceApiClient();
    $moved = $service($repoMove, $apiMove)->rescheduleForBooking(9, gmdate('Y-m-d H:i:s', time() + 7200), gmdate('Y-m-d H:i:s', time() + 9000), 'Asia/Tehran');
    $assert(($moved['state'] ?? '') === 'ready', 'Reschedule must keep the classroom ready.');
    $assert($count($apiMove->calls, 'createSpace') === 0 && $count($apiMove->calls, 'createCalendarEvent') === 0, 'Reschedule must not create another space or event.');
    $assert(($apiMove->calls[0][0] ?? '') === 'updateCalendarEvent' && ($apiMove->calls[0][1] ?? '') === 'event9', 'Reschedule must update the existing event.');
    $cancelled = $service($repoMove, $apiMove)->cancelForBooking(9);
    $assert(!empty($cancelled['cancelled']) && (string) $repoMove->rows[0]->classroom_state === 'cancelled', 'Cancellation must preserve the row and mark it cancelled.');
    $assert($count($apiMove->calls, 'cancelCalendarEvent') === 1 && $count($apiMove->calls, 'endActiveConference') === 1, 'Cancellation must cancel the same event and end its active conference.');
    $assert($count($apiMove->calls, 'createSpace') === 0 && $count($apiMove->calls, 'createCalendarEvent') === 0, 'Cancellation must not create a second meeting.');

    // 13. Booking and test readiness cannot reuse a co-host verdict for a different space.
    // A ready booking whose stored space_name disagrees with its active reference must be
    // reprovisioned for the referenced space rather than returned idempotently.
    $repoBookingMismatch = new GoogleWorkspaceRepository(array((object) array_merge((array) $blockedRow(true), array(
        'id' => 9, 'booking_confirmation_id' => 9, 'classroom_state' => 'ready', 'cohost_state' => 'verified',
        'active_slot' => 1, 'failure_reason_code' => null, 'space_name' => 'spaces/StaleSpace_999',
    ))));
    $repoBookingMismatch->referenceRow = $readyReference(true);
    $apiBookingMismatch = new GoogleWorkspaceApiClient();
    $bookingMismatch = $service($repoBookingMismatch, $apiBookingMismatch)->ensureForBooking(9);
    $assert(($bookingMismatch['state'] ?? '') === 'ready' && empty($bookingMismatch['idempotent']), 'A mismatched ready booking must not be returned idempotently.');
    $assert((string) $repoBookingMismatch->rows[0]->space_name === 'spaces/AppSpace_123', 'Booking readiness must converge space_name to the active reference space.');
    $assert($count($apiBookingMismatch->calls, 'getSpace') === 1 && $count($apiBookingMismatch->calls, 'patchSpace') === 1 && $count($apiBookingMismatch->calls, 'createMember') === 1, 'A mismatched booking must re-prove COHOST on the referenced app space.');
    $assert($count($apiBookingMismatch->calls, 'createSpace') === 0 && $count($apiBookingMismatch->calls, 'createCalendarEvent') === 0, 'Booking mismatch repair must reuse the existing space and Calendar event.');
    $apiBookingMismatch->calls = array();
    $bookingAgain = $service($repoBookingMismatch, $apiBookingMismatch)->ensureForBooking(9);
    $assert(!empty($bookingAgain['idempotent']) && $apiBookingMismatch->calls === array(), 'After convergence the matching ready booking is idempotent.');

    // A reactivated ready booking with a stale space verdict follows the same rule.
    $repoReactivateMismatch = new GoogleWorkspaceRepository(array((object) array_merge((array) $blockedRow(true), array(
        'id' => 9, 'booking_confirmation_id' => 9, 'classroom_state' => 'ready', 'cohost_state' => 'verified',
        'active_slot' => null, 'failure_reason_code' => null, 'space_name' => 'spaces/StaleSpace_999',
    ))));
    $repoReactivateMismatch->referenceRow = $readyReference(true);
    $apiReactivateMismatch = new GoogleWorkspaceApiClient();
    $reactivatedMismatch = $service($repoReactivateMismatch, $apiReactivateMismatch)->ensureForBooking(9);
    $assert(($reactivatedMismatch['state'] ?? '') === 'ready' && empty($reactivatedMismatch['idempotent']) && (int) $repoReactivateMismatch->rows[0]->active_slot === 1, 'Reactivated booking readiness must converge a mismatched space.');
    $assert((string) $repoReactivateMismatch->rows[0]->space_name === 'spaces/AppSpace_123' && $count($apiReactivateMismatch->calls, 'createMember') === 1, 'Reactivated booking readiness must re-verify COHOST for the referenced space.');

    // God Mode test classroom readiness uses the same space-match requirement and join path.
    $testSession = array(
        'activity_type' => 'test', 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 3600),
        'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 5400), 'schedule_timezone' => 'UTC',
        'teacher_id' => 10, 'student_id' => 11, 'tester_email' => 'tester@example.test',
        'reference_code' => 'TEST-DZN-1', 'teacher_name' => 'Teacher', 'student_name' => 'Tester', 'course_name' => 'Delnavazan test',
    );
    $repoTestMismatch = new GoogleWorkspaceRepository(array((object) array_merge((array) $blockedRow(true), array(
        'id' => 42, 'test_session_id' => 555, 'lesson_id' => null, 'booking_confirmation_id' => null,
        'classroom_kind' => 'god_mode_test', 'classroom_state' => 'ready', 'cohost_state' => 'verified',
        'active_slot' => 1, 'failure_reason_code' => null, 'space_name' => 'spaces/StaleSpace_999',
    ))));
    $repoTestMismatch->referenceRow = $readyReference(true);
    $apiTestMismatch = new GoogleWorkspaceApiClient();
    $testMismatch = $service($repoTestMismatch, $apiTestMismatch)->ensureForTestSession(555, $testSession);
    $assert(($testMismatch['state'] ?? '') === 'ready' && empty($testMismatch['idempotent']) && (string) $repoTestMismatch->rows[0]->space_name === 'spaces/AppSpace_123', 'Test-session readiness must converge a mismatched space before reporting ready.');
    $assert($count($apiTestMismatch->calls, 'getSpace') === 1 && $count($apiTestMismatch->calls, 'createMember') === 1 && $count($apiTestMismatch->calls, 'createSpace') === 0, 'Test-session mismatch repair must re-verify COHOST on the referenced app space.');
    $assert($service($repoTestMismatch, new GoogleWorkspaceApiClient())->joinUriForTestSession(555) === 'https://meet.google.com/abc-defg-hij', 'A matching test classroom keeps the join URI available.');
    $repoTestMismatch->rows[0]->space_name = 'spaces/StaleSpace_999';
    $testJoinRejected = false;
    try { $service($repoTestMismatch, new GoogleWorkspaceApiClient())->joinUriForTestSession(555); }
    catch (RuntimeException $error) { $testJoinRejected = $error->getMessage() === 'meet_classroom_unavailable'; }
    $assert($testJoinRejected, 'Test-session join URI must fail closed on a space mismatch.');

    echo "Google Meet co-host Calendar-space unit passed\n";
}
