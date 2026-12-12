<?php
/** Isolated unit test: one unprojectable Teacher assignment is skipped, never fatal to the whole Teacher portal read. */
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
            return array('enrolment_reference' => 'ENR-' . $targetId, 'assignment_state' => 'current');
        }
    }
}
namespace {
    $events = array();
    function do_action($hook, $payload) { global $events; $events[] = array($hook, $payload); }
    final class SkipFakeDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $assignmentIds = array();
        public function prepare($sql, ...$args): string { return vsprintf($sql, $args); }
        public function get_col($sql): array {
            $this->last_error = '';
            if (str_contains($sql, 'dzn_teacher_assignments')) {
                return $this->assignmentIds;
            }
            return array();
        }
    }
    $wpdb = new SkipFakeDB();
    require dirname(__DIR__) . '/src/Portals/PortalAuthenticatedReadService.php';

    $service = new \Delnavazan\Platform\Portals\PortalAuthenticatedReadService();
    $method = new ReflectionMethod($service, 'teacherAssignments');
    $principal = array('id' => 5, 'kind' => 'teacher');

    // Enrolment 2 cannot be projected; 1 and 3 are healthy current assignments.
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$refuse = array(2);
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$seen = array();
    $wpdb->assignmentIds = array(1, 2, 3);

    $assignments = $method->invoke($service, 5, $principal);

    if (count($assignments) !== 2) throw new RuntimeException('Expected 2 visible assignments, got ' . count($assignments));
    $references = array_column($assignments, 'enrolment_reference');
    sort($references);
    if ($references !== array('ENR-1', 'ENR-3')) throw new RuntimeException('The unprojectable assignment was not skipped while valid assignments were lost: ' . json_encode($references));

    $seen = \Delnavazan\Platform\Portals\PortalAccessPolicy::$seen;
    if ($seen !== array(array('teacher_portal', 'assignment', 1), array('teacher_portal', 'assignment', 2), array('teacher_portal', 'assignment', 3))) {
        throw new RuntimeException('Every discovered assignment must still be re-proven: ' . json_encode($seen));
    }

    $skipEvents = array_values(array_filter($events, static fn($e) => $e[0] === 'dzn_portal_assignment_skipped'));
    if (count($skipEvents) !== 1) throw new RuntimeException('Expected exactly one skip event, got ' . count($skipEvents));
    $payload = $skipEvents[0][1];
    if (($payload['enrolment_id'] ?? null) !== 2 || ($payload['kind'] ?? '') !== 'assignment' || ($payload['severity'] ?? '') !== 'warning' || empty($payload['timestamp']) || ($payload['exception_class'] ?? '') !== 'InvalidArgumentException') {
        throw new RuntimeException('Skip event missing correlation fields: ' . json_encode($payload));
    }
    if (str_contains(json_encode($events), 'portal_upstream_aggregate_invalid')) throw new RuntimeException('Skip event leaked the reason code/message');

    // A genuine SELECT failure during re-proof must still be surfaced, never normalised to empty.
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$refuse = array(2);
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$seen = array();
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$dbFailure = true;
    $wpdb->assignmentIds = array(2);
    $wpdb->last_error = '';
    try {
        $method->invoke($service, 5, $principal);
        throw new RuntimeException('A failed SELECT was silently normalised into an empty list');
    } catch (\RuntimeException $error) {
        if ($error->getMessage() !== 'portal_upstream_aggregate_invalid') throw new RuntimeException('Unexpected rejection: ' . $error->getMessage());
    }
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$dbFailure = false;

    echo "Portal assignment skip unit PASS\n";
}
