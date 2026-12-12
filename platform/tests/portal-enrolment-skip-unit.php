<?php
/** Isolated unit test: one unprojectable Student enrolment is skipped, never fatal to the whole Student portal read. */
namespace Delnavazan\Platform\Portals {
    final class PortalPrincipalResolver {
    }
    final class PortalAccessPolicy {
        public static array $refuse = array();
        public static array $seen = array();
        public static bool $dbFailure = false;
        public static function assertObject(string $surface, string $kind, int $targetId, array $principal, ?object $legacyPort = null, ?PortalPrincipalResolver $principals = null): array {
            self::$seen[] = array($surface, $kind, $targetId);
            if (in_array($targetId, self::$refuse, true)) {
                if (self::$dbFailure) {
                    global $wpdb;
                    $wpdb->last_error = 'Synthetic SELECT failure';
                }
                throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
            }
            return array('enrolment_reference' => 'ENR-' . $targetId, 'lifecycle_state' => 'current');
        }
    }
}
namespace {
    $events = array();
    function do_action($hook, $payload) { global $events; $events[] = array($hook, $payload); }
    final class EnrolmentSkipFakeDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $enrolmentIds = array();
        public array $models = array();
        public function prepare($sql, ...$args): string { return vsprintf($sql, $args); }
        public function get_col($sql): array {
            $this->last_error = '';
            if (str_contains($sql, 'dzn_enrolments')) {
                return $this->enrolmentIds;
            }
            return array();
        }
        public function get_var($sql) {
            $this->last_error = '';
            if (preg_match('/WHERE id=(\d+)/', $sql, $match) === 1) {
                return $this->models[(int) $match[1]] ?? 'canonical_student_course_v1';
            }
            return null;
        }
        /** A legacy import whose projection row cannot be assembled. */
        public function get_row($sql) {
            $this->last_error = '';
            return null;
        }
    }
    $wpdb = new EnrolmentSkipFakeDB();
    require dirname(__DIR__) . '/src/Portals/PortalAuthenticatedReadService.php';

    $service = new \Delnavazan\Platform\Portals\PortalAuthenticatedReadService();
    $method = new ReflectionMethod($service, 'studentEnrolments');
    $principal = array('id' => 9, 'kind' => 'student');

    // 1 and 4 project; 2 fails its canonical re-proof; 3 is an unreadable legacy import.
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$refuse = array(2);
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$seen = array();
    $wpdb->enrolmentIds = array(1, 2, 3, 4);
    $wpdb->models = array(3 => 'legacy_phase1');

    $enrolments = $method->invoke($service, 9, $principal);

    if (count($enrolments) !== 2) throw new RuntimeException('Expected 2 visible enrolments, got ' . count($enrolments));
    $references = array_column($enrolments, 'enrolment_reference');
    sort($references);
    if ($references !== array('ENR-1', 'ENR-4')) throw new RuntimeException('The unprojectable enrolment was not skipped while valid enrolments were lost: ' . json_encode($references));

    $seen = \Delnavazan\Platform\Portals\PortalAccessPolicy::$seen;
    if ($seen !== array(array('student_portal', 'enrolment', 1), array('student_portal', 'enrolment', 2), array('student_portal', 'enrolment', 4))) {
        throw new RuntimeException('Every canonical enrolment must still be re-proven: ' . json_encode($seen));
    }

    $skipEvents = array_values(array_filter($events, static fn($e) => $e[0] === 'dzn_portal_enrolment_skipped'));
    if (count($skipEvents) !== 2) throw new RuntimeException('Expected two skip events, got ' . count($skipEvents));
    foreach ($skipEvents as $event) {
        $payload = $event[1];
        if (($payload['student_id'] ?? null) !== 9 || ($payload['kind'] ?? '') !== 'enrolment' || ($payload['severity'] ?? '') !== 'warning' || empty($payload['timestamp']) || ($payload['exception_class'] ?? '') !== 'InvalidArgumentException') {
            throw new RuntimeException('Skip event missing correlation fields: ' . json_encode($payload));
        }
    }
    $skipped = array_map(static fn($e) => $e[1]['enrolment_id'], $skipEvents);
    sort($skipped);
    if ($skipped !== array(2, 3)) throw new RuntimeException('Skip events must name each skipped enrolment: ' . json_encode($skipped));
    if (str_contains(json_encode($events), 'portal_upstream_aggregate_invalid')) throw new RuntimeException('Skip event leaked the reason code/message');

    // A genuine SELECT failure during re-proof must still be surfaced, never normalised to empty.
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$refuse = array(2);
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$seen = array();
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$dbFailure = true;
    $wpdb->enrolmentIds = array(2);
    $wpdb->models = array();
    $wpdb->last_error = '';
    try {
        $method->invoke($service, 9, $principal);
        throw new RuntimeException('A failed SELECT was silently normalised into an empty list');
    } catch (\RuntimeException $error) {
        if ($error->getMessage() !== 'portal_upstream_aggregate_invalid') throw new RuntimeException('Unexpected rejection: ' . $error->getMessage());
    }
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$dbFailure = false;

    echo "Portal enrolment skip unit PASS\n";
}
