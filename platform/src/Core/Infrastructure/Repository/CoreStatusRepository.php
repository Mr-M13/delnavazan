<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

final class CoreStatusRepository {
    private const TABLES = [
        'teachers', 'students', 'instruments', 'courses', 'enrolments',
        'terms', 'lessons', 'lesson_schedule_versions', 'operational_exceptions',
        'teacher_profile_links',
    ];

    public function snapshot(): array {
        global $wpdb;
        $tables = [];
        foreach (self::TABLES as $suffix) {
            $table = $wpdb->prefix . 'dzn_' . $suffix;
            $existsRaw = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            $this->assertQueryOk();
            $exists = $existsRaw === $table;
            $count = null;
            if ($exists) {
                $countRaw = $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
                $this->assertQueryOk();
                if ($countRaw === null || !is_numeric($countRaw)) throw new \RuntimeException('diagnostic_query_failed');
                $count = (int) $countRaw;
            }
            $tables[$suffix] = ['exists' => $exists, 'count' => $count];
        }

        $exceptions = $tables['operational_exceptions']['exists'] ? $wpdb->prefix . 'dzn_operational_exceptions' : null;
        return [
            'tables' => $tables,
            'exception_counts' => [
                'open' => $exceptions ? $this->exceptionCount($exceptions, 'open') : null,
                'acknowledged' => $exceptions ? $this->exceptionCount($exceptions, 'acknowledged') : null,
            ],
        ];
    }

    private function exceptionCount(string $table, string $status): int {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE status = %s", $status));
        $this->assertQueryOk();
        if ($raw === null || !is_numeric($raw)) throw new \RuntimeException('diagnostic_query_failed');
        return (int) $raw;
    }

    private function assertQueryOk(): void {
        global $wpdb;
        if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') throw new \RuntimeException('diagnostic_query_failed');
    }
}
