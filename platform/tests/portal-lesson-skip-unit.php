<?php
/** Isolated unit test: one corrupt canonical lesson is skipped, never fatal to the whole portal read. */
namespace Delnavazan\Platform\Portals {
    final class PortalPrincipalResolver {
    }
    final class PortalAccessPolicy {
        public static array $refuse = array();
        public static array $seen = array();
        public static bool $dbFailure = false;
        public static function assertObject(string $surface, string $kind, int $targetId, array $principal, ?object $legacyPort = null, ?PortalPrincipalResolver $principals = null): array {
            self::$seen[] = $targetId;
            if (in_array($targetId, self::$refuse, true)) {
                if (self::$dbFailure) {
                    global $wpdb;
                    $wpdb->last_error = 'Synthetic SELECT failure';
                }
                throw new \InvalidArgumentException('portal_object_not_owned');
            }
            return array('starts_at_utc' => '2026-12-12 10:00:0' . $targetId, 'lesson_id' => $targetId, 'term_id' => 0);
        }
    }
}
namespace {
    $events = array();
    function do_action($hook, $payload) { global $events; $events[] = array($hook, $payload); }
    final class SkipFakeDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $canonicalIds = array();
        public function prepare($sql, ...$args): string { return vsprintf($sql, $args); }
        public function get_col($sql): array {
            $this->last_error = '';
            if (str_contains($sql, 'canonical_term_lesson_v1')) {
                return $this->canonicalIds;
            }
            return array();
        }
    }
    $wpdb = new SkipFakeDB();
    require dirname(__DIR__) . '/src/Portals/PortalAuthenticatedReadService.php';

    $service = new \Delnavazan\Platform\Portals\PortalAuthenticatedReadService();
    $method = new ReflectionMethod($service, 'lessonsFor');
    $principal = array('id' => 7, 'kind' => 'student');

    // The corrupt lesson (2) fails its per-row ownership re-proof; 1 and 3 are healthy.
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$refuse = array(2);
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$seen = array();
    $wpdb->canonicalIds = array(1, 2, 3);

    $lessons = $method->invoke($service, 'student', 7, $principal, null, null);

    if (count($lessons) !== 2) throw new RuntimeException('Expected 2 visible lessons, got ' . count($lessons));
    $ids = array_column($lessons, 'lesson_id');
    sort($ids);
    if ($ids !== array(1, 3)) throw new RuntimeException('The corrupt lesson was not skipped while valid lessons were lost: ' . json_encode($ids));

    $seen = \Delnavazan\Platform\Portals\PortalAccessPolicy::$seen;
    if ($seen !== array(1, 2, 3)) throw new RuntimeException('Every discovered lesson must still be re-proven: ' . json_encode($seen));

    $skipEvents = array_values(array_filter($events, static fn($e) => $e[0] === 'dzn_portal_lesson_skipped'));
    if (count($skipEvents) !== 1) throw new RuntimeException('Expected exactly one skip event, got ' . count($skipEvents));
    $payload = $skipEvents[0][1];
    if (($payload['lesson_id'] ?? null) !== 2 || ($payload['kind'] ?? '') !== 'student' || ($payload['severity'] ?? '') !== 'warning' || empty($payload['timestamp']) || ($payload['exception_class'] ?? '') !== 'InvalidArgumentException') {
        throw new RuntimeException('Skip event missing correlation fields: ' . json_encode($payload));
    }
    if (str_contains(json_encode($events), 'portal_object_not_owned')) throw new RuntimeException('Skip event leaked the reason code/message');

    // A genuine SELECT failure during re-proof must still be surfaced, never normalised to empty.
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$refuse = array(2);
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$seen = array();
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$dbFailure = true;
    $wpdb->canonicalIds = array(2);
    $wpdb->last_error = '';
    try {
        $method->invoke($service, 'student', 7, $principal, null, null);
        throw new RuntimeException('A failed SELECT was silently normalised into an empty list');
    } catch (\RuntimeException $error) {
        if ($error->getMessage() !== 'portal_upstream_aggregate_invalid') throw new RuntimeException('Unexpected rejection: ' . $error->getMessage());
    }
    \Delnavazan\Platform\Portals\PortalAccessPolicy::$dbFailure = false;

    echo "Portal lesson skip unit PASS\n";
}
