<?php
/** RecordingPlaybackGrantService: guardian binding and non-owner descriptor suppression. */
final class DznPlaybackGuardFakeWpdb {
    public string $prefix = 'wp_';
    public array $lastArgs = array();
    public array $teacherLinks = array();
    public array $studentLinks = array();
    public array $guardianGrants = array();
    public array $students = array();
    public array $teachers = array();
    public function prepare(string $sql, ...$args): string { $this->lastArgs = $args; return $sql . ' --ARGS-- ' . implode('|', array_map(static fn($v) => (string) $v, $args)); }
    public function get_results(string $sql): array {
        if (str_contains($sql, 'teacher_principal_links')) return array_map(static fn(int $id) => (object) array('id' => $id), $this->teacherLinks);
        if (str_contains($sql, 'student_principal_links')) return array_map(static fn(int $id) => (object) array('id' => $id), $this->studentLinks);
        if (str_contains($sql, 'student_acceptance_authority_grants')) {
            $onlyStudent = 0;
            if (str_contains($sql, 'student_id=%d') && str_contains($sql, ' --ARGS-- ')) { [, $raw] = explode(' --ARGS-- ', $sql, 2); $args = explode('|', $raw); $onlyStudent = (int) ($args[count($args) - 1] ?? 0); }
            $rows = array();
            foreach ($this->guardianGrants as $grant) {
                if ($onlyStudent > 0 && (int) $grant->id !== $onlyStudent) continue;
                $rows[] = (object) array('grant_id' => 5, 'id' => (int) $grant->id, 'grant_scope' => (string) ($grant->scope ?? 'service_acceptance'), 'grant_effective_from' => '2026-01-01 00:00:00', 'grant_effective_until' => null);
            }
            return $rows;
        }
        return array();
    }
    public function get_row(string $sql): ?object {
        [$query, $raw] = str_contains($sql, ' --ARGS-- ') ? explode(' --ARGS-- ', $sql, 2) : array($sql, '');
        $args = $raw === '' ? array() : explode('|', $raw);
        if (str_contains($query, 'FROM wp_dzn_lessons')) return (object) array('id' => 1, 'teacher_id' => 2, 'student_id' => 10, 'enrolment_id' => 1, 'current_schedule_version_id' => 1, 'record_model' => 'canonical_term_lesson_v1', 'lifecycle_state' => 'authorised', 'archived_at' => null);
        if (str_contains($query, 'FROM wp_dzn_students s')) return (object) array('id' => 10, 'status' => 'active', 'archived_at' => null, 'classification' => 'adult');
        if (str_contains($query, 'FROM wp_dzn_students WHERE id=')) { $id = (int) ($args[0] ?? 0); return isset($this->students[$id]) ? (object) array('uid' => 'studentuid0000000000000000' . $id, 'reference_code' => 'DZN-STU-' . $id) : null; }
        if (str_contains($query, 'FROM wp_dzn_teachers WHERE id=')) { $id = (int) ($args[0] ?? 0); return isset($this->teachers[$id]) ? (object) array('uid' => 'teacheruid0000000000000000' . $id, 'reference_code' => 'DZN-TCH-' . $id) : null; }
        if (str_contains($query, 'FROM wp_dzn_recording_decisions')) {
            $subjectType = (string) ($args[0] ?? '');
            $purpose = (string) ($args[2] ?? '');
            $code = $purpose === 'teacher_terms' ? 'accepted' : 'allow';
            return (object) array('id' => $subjectType === 'teacher' ? 2 : 3, 'subject_type' => $subjectType, 'subject_id' => (int) ($args[1] ?? 0), 'purpose_code' => $purpose, 'decision_code' => $code, 'notice_version_id' => 1, 'notice_uid' => 'NOTICEUID00000000000000001', 'notice_version_number' => 1, 'decided_at' => '2026-01-01 00:00:00', 'guardian_actor_user_id' => null, 'guardian_authority_grant_id' => null);
        }
        if (str_contains($query, 'FROM wp_dzn_recording_notice_versions WHERE id=')) return (object) array('audience_code' => 'student_lesson_recording', 'language_code' => 'en', 'version_number' => 1);
        return null;
    }
    public function get_var(string $sql) {
        $query = explode(' --ARGS-- ', $sql, 2)[0];
        if (str_contains($query, 'FROM wp_dzn_recording_notice_versions')) return 0;
        if (str_contains($query, 'FROM wp_dzn_student_acceptance_authority_grants')) return 1;
        if (str_contains($query, 'linked_at')) return '2026-01-01 00:00:00';
        return 0;
    }
}
$GLOBALS['wpdb'] = new DznPlaybackGuardFakeWpdb();
$GLOBALS['dzn_user_id'] = 100;
function get_current_user_id(): int { return (int) $GLOBALS['dzn_user_id']; }
function current_time(string $type, bool $gmt = false): string { return '2026-12-24 00:00:00'; }
function get_option(string $key, $default = false) { return $key === 'dzn_recording_service_health' ? array('received_at' => time(), 'archive_available' => true, 'archive_mount_identity' => 'mount') : $default; }

require_once dirname(__DIR__) . '/src/Portals/PortalRule.php';
require_once dirname(__DIR__) . '/src/Portals/PortalPrincipalResolver.php';
require_once dirname(__DIR__) . '/src/Core/Application/ConsentPurposeRegistry.php';
require_once dirname(__DIR__) . '/src/Core/Application/RecordingConsentPolicy.php';
require_once dirname(__DIR__) . '/src/Core/Application/RecordingAuthorisationGate.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingLifecycle.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingFeatureFlags.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingPlaybackPolicy.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingPlaybackGrantService.php';

use Delnavazan\Platform\Core\Application\Recording\RecordingPlaybackGrantService;
use Delnavazan\Platform\Core\Application\Recording\RecordingPlaybackPolicy;

$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$reflection = new ReflectionClass(RecordingPlaybackGrantService::class);
$service = $reflection->newInstanceWithoutConstructor();
$descriptor = $reflection->getMethod('descriptorForRow');
$descriptor->setAccessible(true);
$row = static fn(int $studentId): object => (object) array('uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'lifecycle_state' => 'archived', 'disposition_state' => 'none', 'content_version' => 1, 'lesson_id' => 1, 'teacher_id' => 2, 'student_id' => $studentId);
$db = $GLOBALS['wpdb'];

/* Guardian with an active grant for the recording's student resolves explicitly and owns the descriptor. */
$GLOBALS['dzn_user_id'] = 100;
$db->teacherLinks = array(); $db->studentLinks = array(); $db->guardianGrants = array((object) array('id' => 10)); $db->students = array(10 => true);
$owned = $descriptor->invoke($service, $row(10));
$fail(($owned['recording_uid'] ?? '') === '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'Guardian of the recording student must resolve and receive own descriptor');

/* Guardian of another student must not own that recording (grant filtered by student binding). */
$db->guardianGrants = array((object) array('id' => 10));
$other = $descriptor->invoke($service, $row(11));
$fail(($other['recording_uid'] ?? 'x') === '' && ($other['available'] ?? true) === false, 'Guardian of another student must not receive metadata for the recording');

/* A non-owner teacher account must receive metadata-suppressed empty descriptor. */
$GLOBALS['dzn_user_id'] = 200;
$db->teacherLinks = array(2); $db->studentLinks = array(); $db->guardianGrants = array(); $db->teachers = array(2 => true);
$nonOwner = $descriptor->invoke($service, (object) array_merge((array) $row(10), array('teacher_id' => 3)));
$fail($nonOwner === array('available' => false, 'recording_uid' => '', 'status' => '', 'label' => '', 'state' => '', 'content_version' => 0), 'Non-owner descriptor must expose no recording metadata');

/* A valid teacher owner still receives its descriptor. */
$owner = $descriptor->invoke($service, $row(10));
$fail(($owner['recording_uid'] ?? '') === '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'Teacher owner must retain own descriptor');

/* Pure policy: guardian scope, live consent and withdrawal gates are mandatory. */
$policy = new RecordingPlaybackPolicy();
$base = array(
    'principal_kind' => 'guardian', 'principal_id' => 10, 'teacher_id' => 2, 'student_id' => 10,
    'recording_found' => true, 'guardian_valid' => true, 'guardian_scope_valid' => true,
    'guardian_student_id' => 10, 'consent_current' => true, 'withdrawal_blocking' => false,
    'recording_state' => 'archived', 'disposition_state' => 'none', 'archive_available' => true, 'content_version' => 1,
);
$fail($policy->evaluate($base)['authorised'] === true, 'Authorised guardian with current consent and disposition may play');
$fail($policy->evaluate(array_merge($base, array('guardian_scope_valid' => false)))['reason'] === 'guardian_authority_invalid', 'Invalid guardian scope must deny');
$fail($policy->evaluate(array_merge($base, array('consent_current' => false)))['reason'] === 'consent_not_current', 'Withdrawn or missing live consent must deny');
$fail($policy->evaluate(array_merge($base, array('withdrawal_blocking' => true)))['reason'] === 'withdrawal_blocking', 'Withdrawal disposition must deny');
$fail($policy->evaluate(array_merge($base, array('principal_id' => 11, 'guardian_student_id' => 11)))['reason'] === 'lesson_not_owned', 'Guardian of another student must be denied');
$fail($policy->evaluate(array_merge($base, array('principal_kind' => 'student', 'principal_id' => 10, 'guardian_valid' => false, 'guardian_scope_valid' => false)))['authorised'] === true, 'Owning adult student with live consent may play');

/* Guardian principal resolution still fails closed on expired/revoked/missing grants. */
$GLOBALS['dzn_user_id'] = 100;
$db->teacherLinks = array(); $db->studentLinks = array(); $db->guardianGrants = array((object) array('id' => 10, 'scope' => 'unrelated_scope')); $db->students = array(10 => true);
$badScope = $descriptor->invoke($service, $row(10));
$fail(($badScope['recording_uid'] ?? 'x') === '' && ($badScope['available'] ?? true) === false, 'Guardian grant without playback authority scope must not receive metadata');

echo "Recording playback guardian/non-owner guard unit passed\n";
