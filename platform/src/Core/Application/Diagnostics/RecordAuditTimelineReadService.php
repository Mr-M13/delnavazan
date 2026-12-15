<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics;

/**
 * Paginated, read-only audit timeline for one or more exact record aggregates.
 *
 * Existing record-scoped audit readers are bespoke and private to one workspace. Record diagnostics
 * needs one bounded reader over `platform_audit_events` that never writes, never selects the
 * idempotency key or actor contact details, and fails loudly so the caller can label the source
 * unavailable instead of rendering an empty timeline.
 */
final class RecordAuditTimelineReadService {
    public const MAX_PER_PAGE = 50;

    /**
     * @param array<string,list<int>> $aggregates aggregate type => exact ids
     * @return array{rows:list<array<string,mixed>>,total:int,page:int,per_page:int,pages:int}
     */
    public function forAggregates(array $aggregates, int $page = 1, int $perPage = 25): array {
        global $wpdb;
        $page = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $clauses = array();
        $args = array();
        foreach ($aggregates as $type => $ids) {
            if (!is_string($type) || $type === '') continue;
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $ids), static fn(int $id): bool => $id > 0)));
            if (!$ids) continue;
            $clauses[] = '(e.aggregate_type=%s AND e.aggregate_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . '))';
            $args[] = $type;
            foreach ($ids as $id) $args[] = $id;
        }
        if (!$clauses) return array('rows' => array(), 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'pages' => 1);
        $where = implode(' OR ', $clauses);
        $table = $wpdb->prefix . 'dzn_platform_audit_events';
        $teachers = $wpdb->prefix . 'dzn_teachers';
        $students = $wpdb->prefix . 'dzn_students';
        $totalSql = "SELECT COUNT(*) FROM {$table} e WHERE {$where}";
        $total = $wpdb->get_var($wpdb->prepare($totalSql, ...$args));
        if ((string) $wpdb->last_error !== '') throw new \RuntimeException('audit_read_failed');
        $total = (int) $total;
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT e.id,e.aggregate_type,e.aggregate_id,e.event_type,e.actor_type,e.actor_id,e.reason_code,e.safe_detail,e.occurred_at,
                    COALESCE(NULLIF(u.display_name,''),'') wp_user_name,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),NULLIF(t.persian_name,''),'') teacher_name,
                    COALESCE(NULLIF(s.display_name,''),NULLIF(TRIM(CONCAT_WS(' ',s.first_name,s.last_name)),''),'') student_name
               FROM {$table} e
               LEFT JOIN {$wpdb->users} u ON e.actor_type IN ('administrator','user','staff') AND u.ID=e.actor_id
               LEFT JOIN {$teachers} t ON e.actor_type='teacher' AND t.id=e.actor_id
               LEFT JOIN {$students} s ON e.actor_type IN ('student','student_reply') AND s.id=e.actor_id
              WHERE {$where}
              ORDER BY e.occurred_at DESC,e.id DESC
              LIMIT %d OFFSET %d",
            ...array_merge($args, array($perPage, $offset))
        ));
        if ((string) $wpdb->last_error !== '') throw new \RuntimeException('audit_read_failed');
        $normalised = array();
        foreach (($rows ?: array()) as $row) {
            $detail = RecordDiagnosticsRedaction::auditDetail($row->safe_detail ?? null);
            $event = (string) $row->event_type;
            $actorType = (string) $row->actor_type;
            $normalised[] = array(
                'id' => (int) $row->id,
                'aggregate_type' => (string) $row->aggregate_type,
                'aggregate_id' => (int) $row->aggregate_id,
                'event' => $event,
                'event_label' => self::eventLabel($event),
                'actor_type' => $actorType,
                'actor_id' => $row->actor_id === null ? null : (int) $row->actor_id,
                'actor' => self::actorLabel(
                    $actorType,
                    (string) ($row->wp_user_name ?? ''),
                    (string) ($row->teacher_name ?? ''),
                    (string) ($row->student_name ?? '')
                ),
                'reason' => (string) ($row->reason_code ?? ''),
                'detail' => $detail,
                'occurred_at' => (string) $row->occurred_at,
                'attempt_state' => self::attemptState($event, $detail),
            );
        }
        return array('rows' => $normalised, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'pages' => $pages);
    }

    /**
     * Resolve an audit actor without cross-walking identity spaces.
     *
     * `platform_audit_events.actor_id` is a WordPress user id for administrator/user/staff actors,
     * a dzn_teachers id for `teacher`, and a dzn_students id for `student`/`student_reply`. A WP
     * user row with the same numeric id must never be used as a Teacher or Student name.
     */
    public static function actorLabel(string $actorType, string $wpUserName = '', string $teacherName = '', string $studentName = ''): string {
        $type = strtolower(trim($actorType));
        if (in_array($type, array('administrator', 'user', 'staff'), true)) {
            $name = trim($wpUserName);
            return $name !== '' ? $name : ucfirst($type);
        }
        if ($type === 'teacher') {
            $name = trim($teacherName);
            return $name !== '' ? $name : 'Teacher';
        }
        if (in_array($type, array('student', 'student_reply'), true)) {
            $name = trim($studentName);
            return $name !== '' ? $name : 'Student';
        }
        if ($type === 'system' || $type === '') return 'System';
        return ucfirst(str_replace('_', ' ', $type));
    }

    /** A failed attempt, a retry blocker, a verified cleanup and a verified recovery are distinct. */
    public static function attemptState(string $event, array $detail = array()): string {
        $event = strtolower($event);
        if (str_contains($event, 'retry_blocked') || str_contains($event, 'retry_refused')) return 'blocked';
        if (str_contains($event, 'activation_failed') || str_contains($event, 'attempt_failed') || str_contains($event, 'refused')) return 'failed';
        if (str_contains($event, 'cleanup_verified') || str_contains($event, 'cleanup_completed')) return 'cleanup';
        if (str_contains($event, 'recovery_verified') || str_contains($event, 'recovered')) return 'verified';
        if (str_contains($event, 'claimed')) return 'claimed';
        if (str_contains($event, 'verified') || str_contains($event, 'completed')) return 'verified';
        if (str_contains($event, 'requested') || str_contains($event, 'attempted')) return 'attempted';
        if (!empty($detail['verified'])) return 'verified';
        return 'recorded';
    }

    public static function eventLabel(string $event): string {
        $event = trim($event);
        if ($event === '') return 'Recorded event';
        $words = str_replace(array('_', '-'), ' ', $event);
        return ucfirst($words);
    }
}
