<?php
/** Isolated unit test: one unprojectable legacy class is skipped, never fatal to the whole portal schedule read. */
namespace Delnavazan\Platform\Portals {
    final class PortalPrincipalResolver {
    }
}
namespace {
    $events = array();
    function do_action($hook, $payload) { global $events; $events[] = array($hook, $payload); }
    final class LegacyLessonSkipFakeDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $canonicalIds = array();
        public array $legacyIds = array();
        public array $legacyRows = array();
        public function prepare($sql, ...$args): string { return vsprintf($sql, $args); }
        public function get_col($sql): array {
            $this->last_error = '';
            if (str_contains($sql, 'dzn_canonical_lesson_schedule_versions')) {
                return $this->canonicalIds;
            }
            return $this->legacyIds;
        }
        public function get_row($sql) {
            $this->last_error = '';
            if (preg_match('/l\.id=(\d+)/', $sql, $match) === 1) {
                return $this->legacyRows[(int) $match[1]] ?? null;
            }
            return null;
        }
    }
    $wpdb = new LegacyLessonSkipFakeDB();
    require dirname(__DIR__) . '/src/Core/Application/IntroLessonOutcomeProjection.php';
    require dirname(__DIR__) . '/src/Portals/PortalAuthenticatedReadService.php';

    $service = new \Delnavazan\Platform\Portals\PortalAuthenticatedReadService();
    $method = new ReflectionMethod($service, 'lessonsFor');
    $principal = array('id' => 5, 'kind' => 'teacher');

    // Legacy lesson 7 lost its schedule projection; 8 is a healthy imported class.
    $wpdb->canonicalIds = array();
    $wpdb->legacyIds = array(7, 8);
    $wpdb->legacyRows = array(8 => (object) array(
        'id' => 8,
        'uid' => '01HZZZZZZZZZZZZZZZZZZZZZZZ',
        'reference_code' => 'LEG-8',
        'lesson_type' => 'standard',
        'status' => 'scheduled',
        'student_id' => 12,
        'teacher_id' => 5,
        'booking_request_id' => 0,
        'schedule_id' => 88,
        'starts_at_utc' => '2026-01-05 10:00:00',
        'ends_at_utc' => '2026-01-05 11:00:00',
        'schedule_timezone' => 'Asia/Tehran',
        'course_reference' => 'DZN-CRS-3',
        'course_name_fa' => 'تار',
        'course_name_en' => 'Tar',
        'student_reference' => 'DZN-STU-12',
        'student_name' => 'Synthetic Student',
        'intro_outcome' => '',
    ));

    $lessons = $method->invoke($service, 'teacher', 5, $principal, null, null);

    if (count($lessons) !== 1) throw new RuntimeException('Expected 1 visible legacy lesson, got ' . count($lessons));
    if (($lessons[0]['lesson_uid'] ?? '') !== '01HZZZZZZZZZZZZZZZZZZZZZZZ') throw new RuntimeException('The healthy legacy class was lost: ' . json_encode($lessons));

    $skipEvents = array_values(array_filter($events, static fn($e) => $e[0] === 'dzn_portal_lesson_skipped'));
    if (count($skipEvents) !== 1) throw new RuntimeException('Expected exactly one lesson skip event, got ' . count($skipEvents));
    $payload = $skipEvents[0][1];
    if (($payload['kind'] ?? '') !== 'teacher' || ($payload['lesson_id'] ?? null) !== 7 || ($payload['severity'] ?? '') !== 'warning' || empty($payload['timestamp']) || ($payload['exception_class'] ?? '') !== 'InvalidArgumentException') {
        throw new RuntimeException('Skip event missing correlation fields: ' . json_encode($payload));
    }
    if (str_contains(json_encode($events), 'portal_object_not_portal_visible')) throw new RuntimeException('Skip event leaked the reason code/message');

    echo "Portal legacy lesson skip unit PASS\n";
}
