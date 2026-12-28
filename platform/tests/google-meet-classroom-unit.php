<?php
/** Pure unit proof for the centralized Google Workspace classroom vocabulary. */
$root = dirname(__DIR__);
require_once $root . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomRule.php';
require_once $root . '/src/Integrations/GoogleWorkspace/MeetCoHostRule.php';

$assert = static function (bool $value, string $message): void {
    if (!$value) throw new RuntimeException($message);
};

use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomRule as Rule;

$assert(Rule::ORGANIZER_EMAIL_DEFAULT === 'classroom@delnavazan.com', 'Organizer default changed.');
$assert(str_contains(Rule::SCOPE_SNAPSHOT, 'https://www.googleapis.com/auth/calendar.events'), 'Calendar scope missing.');
$assert(str_contains(Rule::SCOPE_SNAPSHOT, 'https://www.googleapis.com/auth/meetings.space.created'), 'Meet create scope missing.');
$assert(str_contains(Rule::SCOPE_SNAPSHOT, 'https://www.googleapis.com/auth/meetings.space.settings'), 'Meet settings scope missing.');
$assert(str_contains(Rule::SCOPE_SNAPSHOT, 'https://www.googleapis.com/auth/meetings.space.readonly'), 'Meet read scope missing.');
$assert(str_contains(Rule::SCOPE_SNAPSHOT, 'https://www.googleapis.com/auth/drive'), 'Organizer Drive scope missing.');
$assert(str_contains(Rule::SCOPE_SNAPSHOT, 'openid') && str_contains(Rule::SCOPE_SNAPSHOT, 'email'), 'Organizer identity scope missing.');
$assert(!str_contains(Rule::SCOPE_SNAPSHOT, 'https://www.googleapis.com/auth/drive.file'), 'Drive file-picker scope must not be requested.');
$assert(!str_contains(Rule::SCOPE_SNAPSHOT, 'auth/calendar '), 'Full Calendar scope must not be requested.');

$assert(Rule::scopeSetMatches(Rule::SCOPE_SNAPSHOT), 'Exact granted scope set was refused.');
$assert(Rule::scopeSetMatches('email openid https://www.googleapis.com/auth/drive https://www.googleapis.com/auth/meetings.space.readonly https://www.googleapis.com/auth/meetings.space.settings https://www.googleapis.com/auth/meetings.space.created https://www.googleapis.com/auth/calendar.events'), 'Order-independent exact scope set was refused.');

// Google's authorization/token response may return `email` as the equivalent full userinfo scope
// URL, and may echo both spellings. Both forms denote the same single permission.
$normalised = 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/meetings.space.created https://www.googleapis.com/auth/meetings.space.settings https://www.googleapis.com/auth/meetings.space.readonly https://www.googleapis.com/auth/drive openid https://www.googleapis.com/auth/userinfo.email';
$assert(Rule::scopeSetMatches($normalised), 'Google-normalised e-mail identity scope was refused.');
$assert(Rule::scopeSetMatches($normalised . ' email'), 'Google echoing both e-mail scope spellings was refused.');
$assert(Rule::normaliseScopes('email') === Rule::normaliseScopes('https://www.googleapis.com/auth/userinfo.email'), 'Equivalent identity scopes were not canonicalised.');

$required = explode(' ', $normalised);
foreach ($required as $missingScope) {
    $granted = implode(' ', array_values(array_filter($required, static fn(string $scope): bool => $scope !== $missingScope)));
    $assert(!Rule::scopeSetMatches($granted), 'A grant missing a required permission was accepted: ' . $missingScope);
}

foreach (array('https://www.googleapis.com/auth/drive.file', 'https://www.googleapis.com/auth/calendar', 'https://www.googleapis.com/auth/userinfo.profile', 'profile', 'https://www.googleapis.com/auth/gmail.readonly') as $extraScope) {
    $assert(!Rule::scopeSetMatches($normalised . ' ' . $extraScope), 'An unexpected extra grant was accepted: ' . $extraScope);
}

$diagnostics = Rule::scopeDiagnostics($normalised);
$assert($diagnostics['missing'] === array() && $diagnostics['unexpected'] === array(), 'A valid normalised grant must have no diagnostic differences.');
$partial = Rule::scopeDiagnostics('openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/drive https://www.googleapis.com/auth/drive.file');
$assert($partial['missing'] !== array() && in_array('https://www.googleapis.com/auth/calendar.events', $partial['missing'], true), 'Diagnostics must report every missing required permission.');
$assert($partial['unexpected'] !== array() && in_array('https://www.googleapis.com/auth/drive.file', $partial['unexpected'], true), 'Diagnostics must report unexpected permissions.');

$assert(Rule::eventId('lesson:42') === Rule::eventId('lesson:42'), 'Event id is not deterministic.');
$assert(Rule::eventId('lesson:42') !== Rule::eventId('lesson:43'), 'Different lessons collided on one event id.');
$assert(preg_match('/^[0-9a-v]{32}$/D', Rule::eventId('lesson:42')) === 1, 'Event id is not in Google\'s accepted alphabet.');
$assert(Rule::commandDigest('lesson:42', 'create') === Rule::commandDigest('lesson:42', 'create'), 'Command digest is not deterministic.');
$assert(Rule::commandDigest('lesson:42', 'create') !== Rule::commandDigest('lesson:42', 'cancel'), 'Operation was not bound into the command digest.');

$uri = Rule::meetUri('https://meet.google.com/abc-defg-hij');
$assert($uri === 'https://meet.google.com/abc-defg-hij', 'A valid Meet URI was changed.');
$assert(Rule::meetingCode($uri) === 'abc-defg-hij', 'Meeting code extraction failed.');
foreach (array('http://meet.google.com/abc-defg-hij', 'https://evil.example/abc-defg-hij', 'https://meet.google.com/', 'javascript:alert(1)') as $bad) {
    try { Rule::meetUri($bad); throw new RuntimeException('Untrusted Meet URI accepted: ' . $bad); }
    catch (InvalidArgumentException $error) { $assert($error->getMessage() === 'meet_join_uri_untrusted', 'Unexpected Meet URI refusal: ' . $error->getMessage()); }
}

$assert(Rule::rfc3339('2026-11-04 18:30:00') === '2026-11-04T18:30:00Z', 'RFC3339 conversion failed.');
$assert(Rule::fromRfc3339('2026-11-04T18:30:00.123Z') === '2026-11-04 18:30:00', 'UTC database conversion failed.');
$assert(Rule::utc('2026-11-04 18:30:00'), 'A valid UTC instant was refused.');
$assert(!Rule::utc('2026-11-04T18:30:00Z'), 'A non-database UTC shape was accepted.');

$assert(Rule::spaceName('spaces/AbC123') === 'spaces/AbC123', 'A valid space name was refused.');
foreach (array('spaces/../etc', 'spaces/', 'AbC123') as $bad) {
    try { Rule::spaceName($bad); throw new RuntimeException('Bad space accepted: ' . $bad); }
    catch (InvalidArgumentException $error) { $assert($error->getMessage() === 'meet_space_name_invalid', 'Unexpected space refusal: ' . $error->getMessage()); }
}
$assert(Rule::conferenceRecordName('conferenceRecords/abc_DEF-123') === 'conferenceRecords/abc_DEF-123', 'Conference record refused.');
$assert(Rule::recordingName('conferenceRecords/abc/recordings/xyz') === 'conferenceRecords/abc/recordings/xyz', 'Recording name refused.');
$assert(Rule::driveFileId('1kuceFZohVoCh6FulBHxwy6I15Ogpc4hP') === '1kuceFZohVoCh6FulBHxwy6I15Ogpc4hP', 'Drive file id refused.');
foreach (array('short', '../../etc/passwd', 'file id with spaces') as $bad) {
    try { Rule::driveFileId($bad); throw new RuntimeException('Bad Drive file id accepted: ' . $bad); }
    catch (InvalidArgumentException $error) { $assert($error->getMessage() === 'meet_drive_file_id_invalid', 'Unexpected Drive refusal: ' . $error->getMessage()); }
}

$assert(Rule::accessType() === 'OPEN', 'Absent-organizer access type must default to OPEN.');
$assert(in_array(Rule::accessType(), array('OPEN', 'TRUSTED', 'RESTRICTED'), true), 'Access type is outside the supported set.');

/* Capture convergence digest must be deterministic across wall-clock evaluation times. */
require_once $root . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomService.php';
$digestA = \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomService::captureEligibilityDigest(array(
    'eligible' => false, 'reason' => 'recording_provider_not_consent_enforced',
    'evaluated_at' => '2026-12-24 10:00:00', 'provider_control_verified' => false,
));
$digestB = \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomService::captureEligibilityDigest(array(
    'eligible' => false, 'reason' => 'recording_provider_not_consent_enforced',
    'evaluated_at' => '2026-12-24 10:05:00', 'provider_control_verified' => false,
));
$digestC = \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomService::captureEligibilityDigest(array(
    'eligible' => true, 'reason' => 'recording_provider_not_consent_enforced',
    'evaluated_at' => '2026-12-24 10:00:00', 'provider_control_verified' => false,
));
$assert($digestA === $digestB, 'Capture convergence digest must ignore the evaluation timestamp.');
$assert($digestA !== $digestC, 'Capture convergence digest must bind eligibility state.');

/*
 * A signed-in Meet account must be digested with the same canonical evidence function that the
 * Phase-P identity registry uses. An adapter-local sha256 digest made every verified mapping
 * unreachable and silently deferred all automatic attendance.
 */
if (!function_exists('wp_salt')) { function wp_salt(string $scheme = 'auth'): string { return 'unit-salt-' . $scheme; } }
if (!function_exists('wp_json_encode')) { function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); } }
require_once $root . '/src/Core/Application/CanonicalAttendanceIdempotency.php';
require_once $root . '/src/Integrations/GoogleWorkspace/MeetAttendanceService.php';
$attendanceReflection = new ReflectionClass(\Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAttendanceService::class);
$attendanceService = $attendanceReflection->newInstanceWithoutConstructor();
$shapeMethod = $attendanceReflection->getMethod('participantShape');
$shapeMethod->setAccessible(true);
$signedShape = $shapeMethod->invoke($attendanceService, array('name' => 'participants/1', 'signedinUser' => array('user' => 'users/123', 'displayName' => 'Teacher')));
$canonicalDigest = \Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency::evidence('users/123');
$assert($signedShape['account_digest'] === $canonicalDigest, 'A signed-in Meet account must use the canonical identity-registry digest.');
$assert($signedShape['account_digest'] !== hash('sha256', 'dzn-meet-account:users/123'), 'The retired adapter-local Meet digest must not return.');

/* Teacher manual attendance is bounded to seven days after the occurrence end. */
require_once $root . '/src/Core/Application/ManualAttendanceWindowRule.php';
$assert(\Delnavazan\Platform\Core\Application\ManualAttendanceWindowRule::closesAt('2026-11-01 10:00:00') === '2026-11-08 10:00:00', 'The manual attendance window must close exactly seven days after the occurrence end.');
$assert(\Delnavazan\Platform\Core\Application\ManualAttendanceWindowRule::open('2026-11-01 10:00:00', '2026-11-08 09:59:59'), 'The manual attendance window must stay open before the seventh-day boundary.');
$assert(!\Delnavazan\Platform\Core\Application\ManualAttendanceWindowRule::open('2026-11-01 10:00:00', '2026-11-08 10:00:01'), 'The manual attendance window must close after the seventh-day boundary.');
$assert(!\Delnavazan\Platform\Core\Application\ManualAttendanceWindowRule::open('not-a-time'), 'An invalid occurrence end must fail closed.');

/*
 * Missing/incomplete/ambiguous evidence may fall back to the Teacher; contradictory or
 * integrity-sensitive anomalies remain administrator review.
 */
if (!class_exists('DznAttendanceRuleFakeWpdb')) {
    final class DznAttendanceRuleFakeWpdb {
        public string $prefix = 'wp_';
        public array $rows = array();
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        public function get_results(string $sql): array { return $this->rows; }
    }
}
$GLOBALS['wpdb'] = new DznAttendanceRuleFakeWpdb();
require_once $root . '/src/Core/Infrastructure/Repository/CanonicalAttendanceRepository.php';
require_once $root . '/src/Core/Application/TeacherAttendanceFallbackRule.php';
$fallbackRepository = new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository();
$readyCase = (object) array('id' => 1, 'state' => 'ready_for_review');
$GLOBALS['wpdb']->rows = array((object) array('code' => 'teacher_participation_unproven'), (object) array('code' => 'overlap_below_threshold'));
$assert(\Delnavazan\Platform\Core\Application\TeacherAttendanceFallbackRule::allows($readyCase, $fallbackRepository), 'Missing or below-threshold evidence must allow the Teacher fallback.');
$GLOBALS['wpdb']->rows = array((object) array('code' => 'participant_identity_mismatch'));
$assert(!\Delnavazan\Platform\Core\Application\TeacherAttendanceFallbackRule::allows($readyCase, $fallbackRepository), 'A participant identity mismatch must stay with administrator review.');
$assert(!\Delnavazan\Platform\Core\Application\TeacherAttendanceFallbackRule::allows((object) array('id' => 2, 'state' => 'settlement_pending'), $fallbackRepository), 'A pending automatic settlement must not accept a Teacher override.');
$assert(\Delnavazan\Platform\Core\Application\TeacherAttendanceFallbackRule::allows((object) array('id' => 3, 'state' => 'open'), $fallbackRepository), 'An open automatic case must allow the Teacher fallback.');

/*
 * Organizer/liaison attribution must never consume a real participant.
 *
 * The companion reports `joined` from one dedicated organizer account. Correlating it to the
 * nearest signed-in arrival could bind the Teacher instead, which permanently excluded a real
 * attendee from presence counting; a participant account is now never eligible, and a poisoned
 * binding is revoked and re-learned from the remaining candidates.
 */
require_once $root . '/src/Core/Support/Identifier.php';
require_once $root . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceRepository.php';
require_once $root . '/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php';
if (!class_exists('DznMeetLiaisonFakeWpdb')) {
    final class DznMeetLiaisonFakeWpdb {
        public string $prefix = 'wp_';
        public array $sessions = array();
        public array $mappings = array();
        public array $events = array();
        public array $updated = array();
        public string $recorderJoinedAt = '';
        public string $last_error = '';
        public int $insert_id = 0;
        private array $args = array();
        private int $nextId = 100;
        public function prepare(string $sql, mixed ...$args): string { $this->args = $args; return $sql; }
        public function suppress_errors(bool $value = true): bool { return false; }
        public function query(string $sql): int|false { return 0; }
        public function get_var(string $sql): ?string { return $this->recorderJoinedAt === '' ? null : $this->recorderJoinedAt; }
        public function get_row(string $sql): ?object { return null; }
        public function get_col(string $sql): array {
            $digests = array();
            foreach ($this->mappings as $mapping) {
                if ((string) $mapping->participant_role !== 'liaison') continue;
                if ((string) $mapping->state !== 'verified' || $mapping->revoked_at !== null) continue;
                $digests[] = (string) $mapping->provider_account_digest;
            }
            return array_values(array_unique($digests));
        }
        public function get_results(string $sql): array {
            if (str_contains($sql, 'meet_participant_sessions')) return $this->sessions;
            if (str_contains($sql, 'canonical_attendance_participant_mappings')) {
                if (str_contains($sql, "participant_role='liaison'")) {
                    return array_values(array_filter($this->mappings, static fn(object $row): bool =>
                        (string) $row->participant_role === 'liaison' && (string) $row->state === 'verified' && $row->revoked_at === null));
                }
                if (str_contains($sql, 'participant_role=%s')) {
                    $digest = (string) ($this->args[1] ?? '');
                    $role = (string) ($this->args[2] ?? '');
                    return array_values(array_filter($this->mappings, static fn(object $row): bool =>
                        (string) $row->provider_account_digest === $digest && (string) $row->participant_role === $role));
                }
                $digests = array_map('strval', $this->args);
                return array_values(array_filter($this->mappings, static fn(object $row): bool =>
                    in_array((string) $row->provider_account_digest, $digests, true)));
            }
            return array();
        }
        public function insert(string $table, array $data): int {
            $this->insert_id = $this->nextId++;
            if (str_ends_with($table, 'canonical_attendance_participant_mappings')) {
                $data['id'] = $this->insert_id;
                $data['mapping_version'] = 1;
                $this->mappings[] = (object) $data;
            }
            if (str_ends_with($table, 'meet_classroom_events')) $this->events[] = $data;
            return 1;
        }
        public function update(string $table, array $data, array $where): int {
            foreach ($this->mappings as $index => $mapping) {
                if ((int) $mapping->id !== (int) ($where['id'] ?? 0)) continue;
                $this->mappings[$index] = (object) array_merge((array) $mapping, $data);
                $this->updated[] = array('where' => $where, 'data' => $data);
                return 1;
            }
            return 1;
        }
    }
}
$liaisonServiceReflection = new ReflectionClass(\Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAttendanceService::class);
$liaisonService = static function () use ($liaisonServiceReflection): object {
    $service = $liaisonServiceReflection->newInstanceWithoutConstructor();
    foreach (array('repository' => new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository(),
                   'identities' => new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository()) as $name => $value) {
        $property = $liaisonServiceReflection->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($service, $value);
    }
    return $service;
};
$learnLiaison = $liaisonServiceReflection->getMethod('learnLiaison');
$learnLiaison->setAccessible(true);
$classroom = (object) array('id' => 7);

// A Teacher already bound as the liaison is revoked, then the organizer is learned instead.
$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->recorderJoinedAt = '2026-12-01 10:00:30';
$fake->sessions = array(
    (object) array('id' => 1, 'participant_type' => 'signedin', 'participant_account_digest' => 'organizer-digest', 'join_at_utc' => '2026-12-01 10:00:25'),
    (object) array('id' => 2, 'participant_type' => 'signedin', 'participant_account_digest' => 'teacher-digest', 'join_at_utc' => '2026-12-01 10:00:16'),
);
$fake->mappings = array(
    (object) array('id' => 5, 'provider_code' => 'google_meet', 'provider_account_digest' => 'teacher-digest', 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1),
    (object) array('id' => 6, 'provider_code' => 'google_meet', 'provider_account_digest' => 'teacher-digest', 'participant_role' => 'teacher', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1),
);
$learnLiaison->invoke($liaisonService(), $classroom);
$liaisonRows = array_values(array_filter($fake->mappings, static fn(object $row): bool => (string) $row->participant_role === 'liaison' && (string) $row->state === 'verified' && $row->revoked_at === null));
$assert(count($fake->updated) === 1 && ($fake->updated[0]['data']['state'] ?? '') === 'revoked', 'A legacy timing-bound liaison must be revoked.');
$assert($liaisonRows === array(), 'Timing-only attribution must never re-learn organizer identity; with no independently verified liaison the service must defer.');

// A participant arrival nearer than the organizer is never chosen as the liaison.
$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->recorderJoinedAt = '2026-12-01 10:00:10';
$fake->sessions = array(
    (object) array('id' => 1, 'participant_type' => 'signedin', 'participant_account_digest' => 'teacher-digest', 'join_at_utc' => '2026-12-01 10:00:10'),
    (object) array('id' => 2, 'participant_type' => 'signedin', 'participant_account_digest' => 'organizer-digest', 'join_at_utc' => '2026-12-01 10:00:35'),
);
$fake->mappings = array(
    (object) array('id' => 6, 'provider_code' => 'google_meet', 'provider_account_digest' => 'teacher-digest', 'participant_role' => 'teacher', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1),
);
$learnLiaison->invoke($liaisonService(), $classroom);
$liaisonRows = array_values(array_filter($fake->mappings, static fn(object $row): bool => (string) $row->participant_role === 'liaison' && (string) $row->state === 'verified' && $row->revoked_at === null));
$assert($liaisonRows === array(), 'A nearest arrival inside the timing window must not be persisted as a verified organizer identity.');

// A readiness verdict belongs to the space it was proved for. The sealed reference is what produces
// the join link, so a classroom re-pointed at another space must never be reported ready on the old
// verdict: the class would wait at a door nobody inside can open.
$spaceMatch = static fn (string $rowSpace, ?string $refSpace, string $origin = 'app'): bool =>
    \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetCoHostRule::spaceMatches(
        (object) array('space_name' => $rowSpace),
        array(
            'space_name' => $refSpace,
            'space_origin' => $origin,
            'provider_object_reference' => 'eventid',
            'join_uri_reference' => 'https://meet.google.com/abc-defg-hij',
        )
    );
$assert($spaceMatch('spaces/aaa', 'spaces/aaa'), 'A classroom and its active reference on the same space must match.');
$assert(!$spaceMatch('spaces/aaa', 'spaces/bbb'), 'A classroom re-pointed at another space must not serve the old verdict.');
$assert(!$spaceMatch('spaces/aaa', null) && !$spaceMatch('', 'spaces/aaa'), 'A missing space identity on either side must never match.');
$assert(!$spaceMatch('spaces/aaa', 'spaces/aaa', 'calendar'), 'A Calendar-created reference must never be treated as a managed space.');

echo "Google Meet classroom rule unit passed\n";
