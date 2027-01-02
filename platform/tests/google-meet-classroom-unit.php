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
 * Organizer/liaison attribution must never consume a real participant and must distinguish a
 * failed safety read from an absent companion join.
 */
require_once $root . '/src/Core/Support/Identifier.php';
require_once $root . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceRepository.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceRule.php';
require_once $root . '/src/Core/Application/ProviderReferenceVault.php';
require_once $root . '/src/Integrations/GoogleWorkspace/MeetOrganizerAuthority.php';
require_once $root . '/src/Integrations/GoogleWorkspace/MeetAlertService.php';
require_once $root . '/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php';
require_once $root . '/src/Integrations/GoogleWorkspace/IntroAttendanceEvidenceService.php';
require_once $root . '/src/Core/Application/EmergencySuspensionPolicy.php';
require_once $root . '/src/Core/Application/EmergencySuspensionService.php';
require_once $root . '/src/Integrations/GoogleWorkspace/MeetIntroAttendanceService.php';
require_once $root . '/src/Core/Infrastructure/Repository/PostIntroRepository.php';
if (!class_exists('DznMeetLiaisonFakeWpdb')) {
    final class DznMeetLiaisonFakeWpdb {
        public string $prefix = 'wp_';
        public array $sessions = array();
        public array $mappings = array();
        public array $events = array();
        public array $updated = array();
        public array $alerts = array();
        public array $audits = array();
        public array $results = array();
        public array $cols = array();
        public ?object $row = null;
        public string $recorderJoinedAt = '';
        public string $last_error = '';
        public string $failTable = '';
        public bool $failEventInsert = false;
        public int $insert_id = 0;
        public string $spaceOrganizerBinding = '';
        private array $args = array();
        private int $nextId = 100;
        private ?array $txSnapshot = null;
        public function __construct() {
            $this->results['connection'] = (object) array(
                'id' => 1, 'uid' => str_repeat('A', 26), 'active_slot' => 1,
                'connection_state' => 'connected', 'identity_state' => 'verified',
                'identity_digest' => str_repeat('a', 64),
                'connected_at' => '2026-11-01 00:00:00', 'disconnected_at' => null, 'revoked_at' => null,
            );
            $this->results['classroom'] = (object) array('id' => 7, 'space_name' => 'spaces/unit7');
            $this->spaceOrganizerBinding = \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority::bindingReference(str_repeat('A', 26), str_repeat('a', 64));
        }
        public function prepare(string $sql, mixed ...$args): string { $this->args = $args; return $sql; }
        public function suppress_errors(bool $value = true): bool { return false; }
        private function fail(string $sql): bool {
            $this->last_error = '';
            if ($this->failTable !== '' && str_contains($sql, $this->failTable)) {
                $this->last_error = 'simulated_read_failure';
                return true;
            }
            return false;
        }
        public function query(string $sql): int|false {
            if (str_contains($sql, 'SET TRANSACTION') || str_contains($sql, 'START TRANSACTION')) {
                $this->last_error = '';
                $this->txSnapshot = $this->mappings;
                return 1;
            }
            if (str_contains($sql, 'ROLLBACK')) {
                if ($this->txSnapshot !== null) $this->mappings = $this->txSnapshot;
                $this->txSnapshot = null;
                return 1;
            }
            if (str_contains($sql, 'COMMIT')) { $this->txSnapshot = null; return 1; }
            if ($this->fail($sql)) return false;
            if (str_contains($sql, 'UPDATE ') && str_contains($sql, 'canonical_attendance_participant_mappings')) {
                $now = (string) ($this->args[0] ?? '');
                $id = (int) ($this->args[2] ?? 0);
                $version = (int) ($this->args[3] ?? 0);
                foreach ($this->mappings as $index => $mapping) {
                    if ((int) $mapping->id === $id
                        && (int) $mapping->mapping_version === $version
                        && (string) ($mapping->participant_role ?? '') === 'liaison'
                        && (string) ($mapping->state ?? '') === 'verified'
                        && ($mapping->revoked_at ?? null) === null
                        && (int) ($mapping->recorded_by ?? -1) === 0) {
                        $this->mappings[$index] = (object) array_merge((array) $mapping, array(
                            'state' => 'revoked', 'revoked_at' => $now,
                            'mapping_version' => $version + 1, 'updated_at' => $now, 'updated_by' => 0,
                        ));
                        $this->updated[] = array(
                            'where' => array('id' => $id, 'mapping_version' => $version, 'recorded_by' => 0),
                            'data' => array('state' => 'revoked', 'revoked_at' => $now, 'mapping_version' => $version + 1),
                        );
                        return 1;
                    }
                }
                return 0;
            }
            return 0;
        }
        public function get_var(string $sql): ?string {
            if ($this->fail($sql)) return null;
            if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return '1';
            if (str_contains($sql, 'meet_classroom_events')) return $this->recorderJoinedAt === '' ? null : $this->recorderJoinedAt;
            return null;
        }
        public function get_row(string $sql): ?object {
            if ($this->fail($sql)) return null;
            if (str_contains($sql, 'meet_workspace_connections')) return $this->results['connection'] ?? null;
            if (str_contains($sql, 'meet_recording_alerts')) return null;
            if (str_contains($sql, 'booking_request_intro_outcomes')) return null;
            if (str_contains($sql, 'meet_classroom_references')) {
                $id = (int) ($this->args[0] ?? 0);
                $classroom = $this->results['classroom'] ?? null;
                $space = is_object($classroom) ? (string) ($classroom->space_name ?? '') : '';
                if ($id < 1 || $space === '') return null;
                $sealed = (new \Delnavazan\Platform\Core\Application\ProviderReferenceVault())->seal('meet_classroom', $id, array(
                    'space_name' => $space, 'space_origin' => 'app',
                    'space_organizer' => 'classroom@delnavazan.com',
                    'space_organizer_binding' => $this->spaceOrganizerBinding,
                ));
                return (object) array_merge($sealed, array('id' => 1, 'classroom_id' => $id, 'state' => 'active', 'active_slot' => 1));
            }
            if (str_contains($sql, 'meet_classrooms')) return $this->results['classroom'] ?? null;
            if (str_contains($sql, 'booking_request_confirmations c')) return $this->results['confirmation'] ?? null;
            if (str_contains($sql, 'canonical_attendance_participant_mappings') && str_contains($sql, 'WHERE id=%d')) {
                foreach ($this->mappings as $mapping) if ((int) $mapping->id === (int) ($this->args[0] ?? 0)) return $mapping;
                return null;
            }
            return $this->row;
        }
        public function get_col(string $sql): array {
            if ($this->fail($sql)) return array();
            if (str_contains($sql, "participant_role IN ('teacher','student')")) {
                $provider = (string) ($this->args[0] ?? '');
                $digests = array_map('strval', array_slice($this->args, 1));
                $found = array();
                foreach ($this->mappings as $mapping) {
                    if ((string) $mapping->provider_code !== $provider) continue;
                    if (!in_array((string) $mapping->participant_role, array('teacher', 'student'), true)) continue;
                    if ((string) $mapping->state !== 'verified' || $mapping->revoked_at !== null) continue;
                    if (!in_array((string) $mapping->provider_account_digest, $digests, true)) continue;
                    $found[] = (string) $mapping->provider_account_digest;
                }
                return array_values(array_unique($found));
            }
            if (str_contains($sql, 'canonical_attendance_participant_mappings')) {
                $digests = array();
                foreach ($this->mappings as $mapping) {
                    if ((string) $mapping->participant_role !== 'liaison') continue;
                    if ((string) $mapping->state !== 'verified' || $mapping->revoked_at !== null) continue;
                    if (str_contains($sql, 'recorded_by>0') && (int) ($mapping->recorded_by ?? 0) <= 0) continue;
                    $digests[] = (string) $mapping->provider_account_digest;
                }
                return array_values(array_unique($digests));
            }
            if (str_contains($sql, 'meet_classroom_events')) return $this->cols['joined_classrooms'] ?? array();
            if (str_contains($sql, 'platform_audit_events')) return $this->cols['audit'] ?? array();
            return $this->cols['default'] ?? array();
        }
        public function get_results(string $sql): array {
            if ($this->fail($sql)) return array();
            if (str_contains($sql, 'meet_classroom_references')) {
                $id = (int) ($this->args[0] ?? 7);
                if ($id < 1) $id = 7;
                $classroom = $this->results['classroom'] ?? null;
                $space = is_object($classroom) ? (string) ($classroom->space_name ?? '') : '';
                if ($space === '') return array();
                $sealed = (new \Delnavazan\Platform\Core\Application\ProviderReferenceVault())->seal('meet_classroom', $id, array(
                    'space_name' => $space, 'space_origin' => 'app',
                    'space_organizer' => 'classroom@delnavazan.com',
                    'space_organizer_binding' => $this->spaceOrganizerBinding,
                ));
                return array((object) array_merge($sealed, array('id' => 1, 'classroom_id' => $id, 'state' => 'active', 'active_slot' => 1)));
            }
            if (str_contains($sql, 'meet_workspace_connections')) {
                if (isset($this->results['connections']) && is_array($this->results['connections'])) return $this->results['connections'];
                return isset($this->results['connection']) && $this->results['connection'] ? array($this->results['connection']) : array();
            }
            if (str_contains($sql, 'meet_participant_sessions')) return $this->sessions;
            if (str_contains($sql, 'meet_conference_records')) return $this->results['records'] ?? array();
            if (str_contains($sql, 'canonical_attendance_participant_mappings')) {
                if (str_contains($sql, "participant_role='liaison'")) {
                    return array_values(array_filter($this->mappings, static function (object $row) use ($sql): bool {
                        if ((string) $row->participant_role !== 'liaison' || (string) $row->state !== 'verified' || $row->revoked_at !== null) return false;
                        if (str_contains($sql, 'recorded_by=0') && (int) ($row->recorded_by ?? -1) !== 0) return false;
                        if (str_contains($sql, 'recorded_by>0') && (int) ($row->recorded_by ?? -1) <= 0) return false;
                        return true;
                    }));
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
            if ($this->fail($table)) return 0;
            if ($this->failEventInsert && str_ends_with($table, 'meet_classroom_events')) { $this->last_error = 'simulated_event_failure'; return 0; }
            $this->insert_id = $this->nextId++;
            if (str_ends_with($table, 'canonical_attendance_participant_mappings')) {
                $data['id'] = $this->insert_id;
                $data['mapping_version'] = 1;
                $this->mappings[] = (object) $data;
            }
            if (str_ends_with($table, 'meet_classroom_events')) $this->events[] = $data;
            if (str_ends_with($table, 'meet_recording_alerts')) $this->alerts[] = $data;
            if (str_ends_with($table, 'platform_audit_events')) $this->audits[] = $data;
            return 1;
        }
        public function update(string $table, array $data, array $where): int {
            foreach ($this->mappings as $index => $mapping) {
                if ((int) $mapping->id !== (int) ($where['id'] ?? 0)) continue;
                if (isset($where['mapping_version']) && (int) $mapping->mapping_version !== (int) $where['mapping_version']) return 0;
                $this->mappings[$index] = (object) array_merge((array) $mapping, $data);
                $this->updated[] = array('where' => $where, 'data' => $data);
                return 1;
            }
            return 1;
        }
    }
}
$liaisonServiceReflection = new ReflectionClass(\Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAttendanceService::class);
$organizerAuthority = static function () use (&$fake): \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority {
    return new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority(
        new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository(),
        new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository()
    );
};
$liaisonService = static function () use ($liaisonServiceReflection): object {
    $service = $liaisonServiceReflection->newInstanceWithoutConstructor();
    $repository = new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository();
    $identities = new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository();
    foreach (array(
        'repository' => $repository,
        'identities' => $identities,
        'alerts' => new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAlertService($repository),
        'organizer' => new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority($repository, $identities),
    ) as $name => $value) {
        $property = $liaisonServiceReflection->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($service, $value);
    }
    return $service;
};
$learnLiaison = $liaisonServiceReflection->getMethod('learnLiaison');
$learnLiaison->setAccessible(true);
$classroom = (object) array('id' => 7);

// A legacy system-created (recorded_by=0) liaison row is retired by exact id/version with a truthful
// audit event and never re-learned from arrival timing.
$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->recorderJoinedAt = '2026-12-01 10:00:30';
$fake->mappings = array(
    (object) array('id' => 5, 'provider_code' => 'google_meet', 'provider_account_digest' => 'teacher-digest', 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 0),
    (object) array('id' => 6, 'provider_code' => 'google_meet', 'provider_account_digest' => 'teacher-digest', 'participant_role' => 'teacher', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1),
);
$learnResult = $learnLiaison->invoke($liaisonService(), $classroom);
$liaisonRows = array_values(array_filter($fake->mappings, static fn(object $row): bool => (string) $row->participant_role === 'liaison' && (string) $row->state === 'verified' && $row->revoked_at === null));
$assert(!empty($learnResult['ok']), 'Legacy retirement must report success when update and audit commit.');
$assert(count($fake->updated) === 1 && ($fake->updated[0]['data']['state'] ?? '') === 'revoked', 'A legacy timing-bound liaison must be revoked by exact id/version.');
$assert($liaisonRows === array(), 'Timing-only attribution must never re-learn organizer identity.');
$assert(count($fake->events) === 1 && ($fake->events[0]['reason_code'] ?? '') === 'legacy_liaison_attribution_retired', 'Legacy retirement must record a truthful retirement reason.');
$assert(!str_contains((string) ($fake->events[0]['provider_detail'] ?? ''), 'canonical Teacher or Student'), 'Retirement audit must not claim the account was proven to be a canonical participant.');

// A failed audit insert rolls back the revocation update; retry then commits both atomically.
$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->mappings = array(
    (object) array('id' => 5, 'provider_code' => 'google_meet', 'provider_account_digest' => 'legacy-digest', 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 0),
);
$fake->failEventInsert = true;
$failedLearn = $learnLiaison->invoke($liaisonService(), $classroom);
$assert(empty($failedLearn['ok']) && ($failedLearn['reason'] ?? '') === 'legacy_liaison_retirement_failed', 'A failed retirement audit must return an explicit blocking result.');
$failedRow = array_values(array_filter($fake->mappings, static fn(object $row): bool => (int) $row->id === 5))[0];
$assert((string) $failedRow->state === 'verified' && (int) $failedRow->mapping_version === 1 && $failedRow->revoked_at === null, 'A failed retirement audit must roll back the revocation update.');
$assert($fake->events === array(), 'A failed retirement audit must not leave an audit event.');
$fake->failEventInsert = false;
$retryLearn = $learnLiaison->invoke($liaisonService(), $classroom);
$retriedRow = array_values(array_filter($fake->mappings, static fn(object $row): bool => (int) $row->id === 5))[0];
$assert(!empty($retryLearn['ok']) && (string) $retriedRow->state === 'revoked' && (int) $retriedRow->mapping_version === 2 && count($fake->events) === 1, 'Retry after removing the audit failure must commit revocation and audit together.');

// An independently verified liaison row (recorded_by>0) is preserved while legacy rows are retired.
$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->mappings = array(
    (object) array('id' => 5, 'provider_code' => 'google_meet', 'provider_account_digest' => 'legacy-digest', 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 0),
    (object) array('id' => 9, 'provider_code' => 'google_meet', 'provider_account_digest' => 'verified-organizer-digest', 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1),
);
$learnLiaison->invoke($liaisonService(), $classroom);
$legacy = array_values(array_filter($fake->mappings, static fn(object $row): bool => (int) $row->id === 5))[0];
$verified = array_values(array_filter($fake->mappings, static fn(object $row): bool => (int) $row->id === 9))[0];
$assert((string) $legacy->state === 'revoked' && (int) $legacy->mapping_version === 2, 'Legacy liaison row must be revoked once.');
$assert((string) $verified->state === 'verified' && (int) $verified->mapping_version === 1, 'An independently verified liaison row must be preserved untouched.');
$repository = new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository();
$assert(count($repository->verifiedLiaisonMappings('google_meet')) === 1 && (int) $repository->verifiedLiaisonMappings('google_meet')[0]->id === 9, 'Only independently recorded liaison rows remain in the verified liaison registry.');

// A nearest arrival inside the timing window must never be persisted as verified identity.
$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->recorderJoinedAt = '2026-12-01 10:00:10';
$fake->mappings = array(
    (object) array('id' => 6, 'provider_code' => 'google_meet', 'provider_account_digest' => 'teacher-digest', 'participant_role' => 'teacher', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1),
);
$learnLiaison->invoke($liaisonService(), $classroom);
$liaisonRows = array_values(array_filter($fake->mappings, static fn(object $row): bool => (string) $row->participant_role === 'liaison'));
$assert($liaisonRows === array() && $fake->updated === array(), 'A nearest arrival inside the timing window must not be persisted as a verified organizer identity.');

// Organizer authority: occurrence-bound connection identity, stale/conflict/ambiguous refusal and read failures.
$occurrenceState = static fn(): array => $organizerAuthority()->forOccurrence(7, '2026-12-01 10:00:00', '2026-12-01 10:05:00');
$occurrenceWithSpan = static fn(array $span): array => $organizerAuthority()->forOccurrence(7, '2026-12-01 10:00:00', '2026-12-01 10:05:00', \Delnavazan\Platform\Core\Application\CanonicalAttendanceRule::RULE_VERSION, array($span));
$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$noLiaison = $occurrenceState();
$assert(!empty($noLiaison['defer']) && ($noLiaison['reason'] ?? '') === 'organizer_liaison_unverified', 'A valid occurrence organizer connection without a verified liaison must defer; absence of a companion event is not proof the organizer is absent.');
$validBindingDigest = \Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency::evidence($fake->spaceOrganizerBinding);
$fake->mappings = array((object) array('id' => 30, 'provider_code' => 'google_meet', 'provider_account_digest' => str_repeat('e', 64), 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1, 'evidence_reference_digest' => $validBindingDigest));
$state = $occurrenceState();
$assert(empty($state['defer']) && $state['liaison'] === array(str_repeat('e', 64)), 'A current-authority verified liaison is required and trusted for automatic attendance.');
$validSpan = array('start_utc' => '2026-12-01 10:00:00', 'end_utc' => '2026-12-01 10:05:00', 'record_id' => 21, 'space_name' => 'spaces/unit7');
$state = $occurrenceWithSpan($validSpan);
$assert(empty($state['defer']) && $state['conference_record_ids'] === array(21), 'A conference in the verified classroom space must be authorized with its record id.');
$missingSpaceState = $occurrenceWithSpan(array_merge($validSpan, array('space_name' => '')));
$assert(!empty($missingSpaceState['defer']) && ($missingSpaceState['reason'] ?? '') === 'organizer_conference_space_unverified', 'A conference without host-space provenance must defer.');
$foreignSpaceState = $occurrenceWithSpan(array_merge($validSpan, array('space_name' => 'spaces/other-owned-space')));
$assert(!empty($foreignSpaceState['defer']) && ($foreignSpaceState['reason'] ?? '') === 'organizer_conference_space_unverified', 'A conference in an unsealed or foreign space must defer.');
$fake->results['records'] = array((object) array('id' => 21, 'space_name' => 'spaces/unit7', 'start_time' => '2026-12-01 10:00:00', 'end_time' => '2026-12-01 10:05:00'));
$validSpaceBinding = $fake->spaceOrganizerBinding;
$fake->spaceOrganizerBinding = '';
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'organizer_space_ownership_unverified', 'A provisioned space without a durable organizer binding must defer.');
$fake->spaceOrganizerBinding = \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority::bindingReference(str_repeat('B', 26), str_repeat('b', 64));
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'organizer_binding_stale', 'A space owned by a different organizer connection must defer as stale.');
$fake->spaceOrganizerBinding = $validSpaceBinding;
$fake->mappings = array();
$fake->recorderJoinedAt = '2026-12-01 10:00:30';
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'recorder_join_without_liaison', 'A companion join without an occurrence-authority liaison must defer.');

$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$binding = $organizerAuthority()->currentBinding();
$assert(!empty($binding['ok']) && !empty($binding['binding_reference']), 'A valid organizer connection must produce a binding reference.');
$bindingDigest = \Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency::evidence((string) $binding['binding_reference']);
$fake->mappings = array(
    (object) array('id' => 10, 'provider_code' => 'google_meet', 'provider_account_digest' => str_repeat('b', 64), 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1, 'evidence_reference_digest' => $bindingDigest),
);
$fake->recorderJoinedAt = '2026-12-01 10:00:30';
$state = $occurrenceState();
$assert(empty($state['defer']) && $state['liaison'] === array(str_repeat('b', 64)) && !empty($state['current_mapping_ids']), 'An occurrence-authority bound liaison must satisfy and exclude the organizer.');

$fake->mappings = array(
    (object) array('id' => 10, 'provider_code' => 'google_meet', 'provider_account_digest' => str_repeat('b', 64), 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1, 'evidence_reference_digest' => str_repeat('c', 64)),
);
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'organizer_binding_stale' && $state['stale_digests'] === array(str_repeat('b', 64)), 'A liaison bound to an old organizer connection identity must be refused as stale.');

$fake->mappings[] = (object) array('id' => 11, 'provider_code' => 'google_meet', 'provider_account_digest' => str_repeat('b', 64), 'participant_role' => 'teacher', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1);
$fake->mappings[0]->evidence_reference_digest = $bindingDigest;
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'organizer_liaison_participant_conflict' && $state['conflict_digests'] === array(str_repeat('b', 64)), 'A liaison account also verified as Teacher/Student must be refused as a conflict.');

$fake->mappings = array(
    (object) array('id' => 10, 'provider_code' => 'google_meet', 'provider_account_digest' => str_repeat('b', 64), 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1, 'evidence_reference_digest' => $bindingDigest),
    (object) array('id' => 12, 'provider_code' => 'google_meet', 'provider_account_digest' => str_repeat('d', 64), 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1, 'evidence_reference_digest' => $bindingDigest),
);
$state = $organizerAuthority()->resolveAuthority();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'organizer_liaison_ambiguous' && !empty($state['ambiguous']), 'Two current-authority liaison accounts must be refused as ambiguous.');

// A newly verified organizer B cannot be substituted for the organizer of a conference held under
// organizer A: the occurrence connection is historical A while the only liaison binding is B.
$historicalConnection = (object) array(
    'id' => 2, 'uid' => str_repeat('H', 26), 'active_slot' => null,
    'connection_state' => 'disconnected', 'identity_state' => 'verified',
    'identity_digest' => str_repeat('c', 64),
    'connected_at' => '2026-11-30 00:00:00', 'disconnected_at' => '2026-12-02 00:00:00', 'revoked_at' => null,
);
$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->results['connections'] = array($historicalConnection);
$fake->recorderJoinedAt = '2026-12-01 10:00:30';
$fake->mappings = array(
    (object) array('id' => 20, 'provider_code' => 'google_meet', 'provider_account_digest' => str_repeat('e', 64), 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1, 'evidence_reference_digest' => $bindingDigest),
);
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'organizer_binding_stale', 'A liaison bound to a later organizer connection must not satisfy an older occurrence.');

$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->results['connection'] = null;
$fake->mappings = array(
    (object) array('id' => 21, 'provider_code' => 'google_meet', 'provider_account_digest' => str_repeat('f', 64), 'participant_role' => 'liaison', 'state' => 'verified', 'revoked_at' => null, 'mapping_version' => 1, 'recorded_by' => 1, 'evidence_reference_digest' => $bindingDigest),
);
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'organizer_binding_stale', 'A liaison without a matching occurrence organizer connection must fail closed.');

$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->results['connection']->identity_state = 'unverified';
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'organizer_authority_unavailable', 'An unverified organizer connection identity must fail closed.');

$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->failTable = 'canonical_attendance_participant_mappings';
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'liaison_registry_unavailable', 'A failed liaison registry read must defer rather than look like an empty registry.');

$GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
$fake->recorderJoinedAt = '2026-12-01 10:00:30';
$fake->failTable = 'meet_classroom_events';
$state = $occurrenceState();
$assert(!empty($state['defer']) && ($state['reason'] ?? '') === 'recorder_state_unavailable', 'A failed recorder history read must defer rather than look like no companion joined.');

// Intro settlement uses the same checked reads and defers before any assessment/outcome.
$introReflection = new ReflectionClass(\Delnavazan\Platform\Integrations\GoogleWorkspace\MeetIntroAttendanceService::class);
$introService = static function () use ($introReflection): object {
    $service = $introReflection->newInstanceWithoutConstructor();
    $repository = new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository();
    $identities = new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository();
    foreach (array(
        'repository' => $repository,
        'postIntro' => new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository(),
        'identities' => $identities,
        'alerts' => new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAlertService($repository),
        'evidence' => new \Delnavazan\Platform\Integrations\GoogleWorkspace\IntroAttendanceEvidenceService($repository, $identities),
        'organizer' => new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority($repository, $identities),
    ) as $name => $value) {
        $property = $introReflection->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($service, $value);
    }
    return $service;
};
$introFixture = static function () use (&$fake): void {
    $GLOBALS['wpdb'] = $fake = new DznMeetLiaisonFakeWpdb();
    $fake->results = array_merge($fake->results, array(
        'classroom' => (object) array('id' => 77, 'space_name' => 'spaces/unit-intro', 'booking_confirmation_id' => 55, 'lesson_id' => 0, 'active_slot' => 1, 'classroom_state' => 'ready', 'starts_at_utc' => '2026-12-01 10:00:00', 'ends_at_utc' => '2026-12-01 10:05:00'),
        'confirmation' => (object) array('id' => 55, 'uid' => 'uid-intro', 'booking_request_id' => 66, 'state' => 'confirmed', 'privacy_erased_at' => null, 'starts_at_utc' => '2026-12-01 10:00:00', 'ends_at_utc' => '2026-12-01 10:05:00', 'version' => 1),
        'records' => array((object) array('id' => 88, 'classroom_id' => 77, 'space_name' => 'spaces/unit-intro', 'start_time' => '2026-12-01 10:00:00', 'end_time' => '2026-12-01 10:05:00', 'confirmation_version' => null)),
    ));
};
$introFixture();
$fake->failTable = 'canonical_attendance_participant_mappings';
$result = $introService()->settleClassroom(77, '2026-12-01 12:00:00');
$assert(($result['state'] ?? '') === 'liaison_unresolved' && ($result['reason'] ?? '') === 'liaison_registry_unavailable', 'Intro settlement must defer on a failed liaison registry read.');
$assert(($fake->alerts[0]['detail_code'] ?? '') === 'liaison_registry_unavailable', 'Intro settlement must raise the organizer-state alert on liaison read failure.');

$introFixture();
$fake->recorderJoinedAt = '2026-12-01 10:00:30';
$fake->failTable = 'meet_classroom_events';
$result = $introService()->settleClassroom(77, '2026-12-01 12:00:00');
$assert(($result['state'] ?? '') === 'liaison_unresolved' && ($result['reason'] ?? '') === 'recorder_state_unavailable', 'Intro settlement must defer on a failed recorder-status read.');
$assert(($fake->alerts[0]['detail_code'] ?? '') === 'recorder_state_unavailable', 'Intro settlement must raise the organizer-state alert on recorder read failure.');

$introFixture();
$fake->recorderJoinedAt = '2026-12-01 10:00:30';
$result = $introService()->settleClassroom(77, '2026-12-01 12:00:00');
$assert(($result['state'] ?? '') === 'liaison_unresolved' && ($result['reason'] ?? '') === 'recorder_join_without_liaison', 'Intro settlement must defer when a companion joined without independently verified organizer identity.');
$assert(($fake->alerts[0]['detail_code'] ?? '') === 'recorder_join_without_liaison', 'Intro settlement must surface the unresolved companion alert.');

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

/* Verified provider scope is distinct from per-event provenance and keeps legacy sessions scoped. */
require_once $root . '/src/Core/Application/CanonicalAttendanceValidator.php';
$scopeRule = \Delnavazan\Platform\Core\Application\CanonicalAttendanceRule::class;
$scopeDigestA = 's' . str_repeat('d', 63);
$scopeDigestB = 's' . str_repeat('e', 63);
$livekitEvidence = static fn(string $account, ?string $scope): object => (object) array(
    'id' => 1, 'evidence_kind' => 'provider_interval', 'provider_code' => 'livekit',
    'provider_account_digest' => hash('sha256', $account), 'provider_session_digest' => $scope,
    'provenance_digest' => hash('sha256', 'event:'.$account), 'join_at_utc' => '2026-12-01 10:00:00', 'leave_at_utc' => '2026-12-01 10:20:00',
);
$sameRoom = $scopeRule::assessScopedPresence(array($livekitEvidence('t', $scopeDigestA), $livekitEvidence('s', $scopeDigestA)), '2026-12-01 10:00:00', '2026-12-01 10:05:00');
$assert($sameRoom['eligible'] === true && $sameRoom['seconds'] === 1200, 'Two connections in one verified LiveKit room instance must qualify.');
$splitRoom = $scopeRule::assessScopedPresence(array($livekitEvidence('t', $scopeDigestA), $livekitEvidence('s', $scopeDigestB)), '2026-12-01 10:00:00', '2026-12-01 10:05:00');
$assert($splitRoom['eligible'] === false && $splitRoom['seconds'] === 0 && in_array('participants_below_two', $splitRoom['anomalies'], true), 'Separate LiveKit room instances must never combine into co-presence.');
$unscopedRoom = $scopeRule::assessScopedPresence(array($livekitEvidence('t', null), $livekitEvidence('s', null)), '2026-12-01 10:00:00', '2026-12-01 10:05:00');
$assert($unscopedRoom['eligible'] === false && in_array('provider_conference_unverified', $unscopedRoom['anomalies'], true), 'Unverified room-instance evidence must route to review.');
$meetScope = hash('sha256', 'google-meet-conference:record-1');
$meetEvidence = static fn(string $role, int $resolved, string $session, string $provenance): object => (object) array(
    'evidence_kind' => 'provider_interval', 'provider_code' => 'google_meet', 'participant_role' => $role,
    'verification_state' => 'verified', 'participant_identity_state' => 'resolved',
    'resolved_teacher_id' => $role === 'teacher' ? $resolved : null, 'resolved_student_id' => $role === 'student' ? $resolved : null,
    'provider_account_digest' => hash('sha256', $role), 'provider_session_digest' => $session, 'provenance_digest' => $provenance,
    'join_at_utc' => '2026-12-01 10:00:00', 'leave_at_utc' => '2026-12-01 10:20:00',
);
$explicitScopeA = 's' . str_repeat('a', 63);
$explicitScopeB = 's' . str_repeat('b', 63);
$sharedProvenance = hash('sha256', 'shared-per-event-provenance');
$explicitTeacher = $meetEvidence('teacher', 7, $explicitScopeA, $sharedProvenance);
$explicitStudent = $meetEvidence('student', 8, $explicitScopeB, $sharedProvenance);
$assert($scopeRule::providerScope($explicitTeacher) === 'google_meet:' . substr($explicitScopeA, 1) && $scopeRule::providerScope($explicitStudent) === 'google_meet:' . substr($explicitScopeB, 1), 'Explicit marked Meet scopes must be authoritative and never overridden by shared provenance.');
$explicitSplit = $scopeRule::assessScopedPresence(array($explicitTeacher, $explicitStudent), '2026-12-01 10:00:00', '2026-12-01 10:05:00');
$assert($explicitSplit['eligible'] === false && $explicitSplit['seconds'] === 0 && in_array('participants_below_two', $explicitSplit['anomalies'], true), 'Distinct explicit Meet scopes with shared provenance must not pool into co-presence.');
$mixedConferenceHash = hash('sha256', 'mixed-conference-reference');
$mixedLegacy = $meetEvidence('teacher', 7, hash('sha256', 'legacy-session-mixed'), $mixedConferenceHash);
$mixedMarked = $meetEvidence('student', 8, 's' . substr($mixedConferenceHash, 0, 63), hash('sha256', 'other-provenance'));
$assert($scopeRule::providerScope($mixedLegacy) === 'google_meet:' . substr($mixedConferenceHash, 0, 63) && $scopeRule::providerScope($mixedMarked) === $scopeRule::providerScope($mixedLegacy), 'Legacy and marked Meet evidence for one authorized conference must normalize to one scope.');
$mixedSameUncorroborated = $scopeRule::assessScopedPresence(array($mixedLegacy, $mixedMarked), '2026-12-01 10:00:00', '2026-12-01 10:05:00');
$assert($mixedSameUncorroborated['eligible'] === false && $mixedSameUncorroborated['seconds'] === 0 && in_array('provider_organizer_exclusion_unverified', $mixedSameUncorroborated['anomalies'], true), 'Uncorroborated legacy Meet evidence must never contribute automatically beside marked evidence.');
$mixedLegacyScope = $scopeRule::providerScope($mixedLegacy);
$mixedSame = $scopeRule::assessScopedPresence(array($mixedLegacy, $mixedMarked), '2026-12-01 10:00:00', '2026-12-01 10:05:00', array($mixedLegacyScope => true));
$assert($mixedSame['eligible'] === true && $mixedSame['seconds'] === 1200, 'Corroborated legacy and marked evidence for one conference must preserve co-presence.');
$meetTeacher = $meetEvidence('teacher', 7, hash('sha256', 'session-t'), $meetScope);
$meetStudent = $meetEvidence('student', 8, hash('sha256', 'session-s'), $meetScope);
$assert($scopeRule::providerScope($meetTeacher) === 'google_meet:'.substr($meetScope,0,63) && $scopeRule::providerScope($meetStudent) === 'google_meet:'.substr($meetScope,0,63), 'Legacy Meet rows must share the authorized conference provenance scope.');
$meetLegacyScope = $scopeRule::providerScope($meetTeacher);
$legacyUncorroborated = $scopeRule::legacyScopedAssessment(array($meetTeacher, $meetStudent), '2026-12-01 10:00:00', '2026-12-01 10:05:00', 7, 8);
$assert($legacyUncorroborated['eligible'] === false && $legacyUncorroborated['seconds'] === 0 && in_array('provider_organizer_exclusion_unverified', $legacyUncorroborated['anomalies'], true), 'Uncorroborated legacy Meet rows must stay in review.');
$legacySame = $scopeRule::legacyScopedAssessment(array($meetTeacher, $meetStudent), '2026-12-01 10:00:00', '2026-12-01 10:05:00', 7, 8, array($meetLegacyScope => true));
$assert($legacySame['eligible'] === true && $legacySame['seconds'] === 1200, 'Corroborated legacy same-conference Teacher and Student overlap must remain eligible.');
$meetSplitStudent = clone $meetStudent;
$meetSplitStudent->provenance_digest = hash('sha256', 'google-meet-conference:record-2');
$meetSplitScope = $scopeRule::providerScope($meetSplitStudent);
$legacySplit = $scopeRule::legacyScopedAssessment(array($meetTeacher, $meetSplitStudent), '2026-12-01 10:00:00', '2026-12-01 10:05:00', 7, 8, array($meetLegacyScope => true, $meetSplitScope => true));
$assert($legacySplit['eligible'] === false && $legacySplit['seconds'] === 0 && in_array('overlap_below_threshold', $legacySplit['anomalies'], true), 'Corroborated legacy split-conference evidence must stay in administrator review.');

/* Corroboration marker mask round-trips bit 63 and lower bits without float loss and rejects invalid bits. */
$maskEvidence = array();
for ($i = 0; $i < 64; $i++) {
    $maskEvidence[] = (object) array(
        'id' => $i + 1,
        'provider_code' => 'google_meet',
        'evidence_kind' => 'provider_interval',
        'provider_session_digest' => hash('sha256', 'mask-session-' . $i),
        'provenance_digest' => hash('sha256', 'mask-conference-' . $i),
    );
}
$maskScopes = $scopeRule::legacyMeetScopes($maskEvidence);
$assert(count($maskScopes) === 64, 'Mask fixture must expose 64 distinct legacy scopes.');
$edgeCorroborated = array($maskScopes[0] => true, $maskScopes[63] => true);
$edgeMask = $scopeRule::legacyCorroborationMarker($maskEvidence, $edgeCorroborated);
$assert($edgeMask === '8000000000000001', 'Legacy corroboration mask must round-trip bit 0 and bit 63 exactly: ' . $edgeMask);
$assert($scopeRule::legacyCorroborationScopes($maskScopes, (string) $edgeMask) === $edgeCorroborated, 'Legacy corroboration mask decode must recover bit 0 and bit 63 scopes exactly.');
$assert($scopeRule::legacyCorroborationMarker($maskEvidence, array()) === '0000000000000000', 'No corroborated legacy scope must encode the zero mask.');
$assert($scopeRule::legacyCorroborationScopes($maskScopes, '0000000000000000') === array(), 'Zero mask must decode to no corroborated scopes.');
$allCorroborated = $scopeRule::legacyCorroborationMarker($maskEvidence, array_fill_keys($maskScopes, true));
$assert($allCorroborated === 'ffffffffffffffff', 'All 64 corroborated legacy scopes must encode the full mask: ' . (string) $allCorroborated);
$assert($scopeRule::legacyCorroborationScopes($maskScopes, (string) $allCorroborated) === array_fill_keys($maskScopes, true), 'Full mask must decode all 64 legacy scopes.');
$oneScope = array($maskScopes[0]);
$assert($scopeRule::legacyCorroborationScopes($oneScope, '0000000000000002') === null, 'A marker bit beyond the known legacy scope count must be rejected.');
$assert($scopeRule::legacyCorroborationScopes($oneScope, '8000000000000001') === null, 'A high invalid marker bit must be rejected without float loss.');
$assert($scopeRule::legacyCorroborationScopes($oneScope, 'zzzzzzzzzzzzzzzz') === null, 'A malformed marker must be rejected.');

echo "Google Meet classroom rule unit passed\n";
