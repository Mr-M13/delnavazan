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
    public function prepare(string $sql, ...$args): string { $this->lastArgs = $args; return $sql; }
    public function get_results(string $sql): array {
        if (str_contains($sql, 'teacher_principal_links')) return array_map(static fn(int $id) => (object) array('id' => $id), $this->teacherLinks);
        if (str_contains($sql, 'student_principal_links')) return array_map(static fn(int $id) => (object) array('id' => $id), $this->studentLinks);
        if (str_contains($sql, 'student_acceptance_authority_grants')) {
            $filtered = $sql;
            $onlyStudent = str_contains($sql, 'student_id=%d') ? (int) ($this->lastArgs[count($this->lastArgs) - 1] ?? 0) : 0;
            $rows = array();
            foreach ($this->guardianGrants as $grant) {
                if ($onlyStudent > 0 && (int) $grant->id !== $onlyStudent) continue;
                $rows[] = (object) array('grant_id' => 5, 'id' => (int) $grant->id, 'grant_scope' => 'service_acceptance', 'grant_effective_from' => '2026-01-01 00:00:00', 'grant_effective_until' => null);
            }
            return $rows;
        }
        return array();
    }
    public function get_row(string $sql): ?object {
        $id = (int) ($this->lastArgs[0] ?? 0);
        if (str_contains($sql, 'FROM wp_dzn_students WHERE id=')) return isset($this->students[$id]) ? (object) array('uid' => 'studentuid0000000000000000' . $id, 'reference_code' => 'DZN-STU-' . $id) : null;
        if (str_contains($sql, 'FROM wp_dzn_teachers WHERE id=')) return isset($this->teachers[$id]) ? (object) array('uid' => 'teacheruid0000000000000000' . $id, 'reference_code' => 'DZN-TCH-' . $id) : null;
        return null;
    }
    public function get_var(string $sql) { return '2026-01-01 00:00:00'; }
}
$GLOBALS['wpdb'] = new DznPlaybackGuardFakeWpdb();
$GLOBALS['dzn_user_id'] = 100;
function get_current_user_id(): int { return (int) $GLOBALS['dzn_user_id']; }
function current_time(string $type, bool $gmt = false): string { return '2026-12-24 00:00:00'; }
function get_option(string $key, $default = false) { return $key === 'dzn_recording_service_health' ? array('received_at' => time(), 'archive_available' => true, 'archive_mount_identity' => 'mount') : $default; }

require_once dirname(__DIR__) . '/src/Portals/PortalRule.php';
require_once dirname(__DIR__) . '/src/Portals/PortalPrincipalResolver.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingLifecycle.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingFeatureFlags.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingPlaybackPolicy.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingPlaybackGrantService.php';

use Delnavazan\Platform\Core\Application\Recording\RecordingPlaybackGrantService;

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

echo "Recording playback guardian/non-owner guard unit passed\n";
