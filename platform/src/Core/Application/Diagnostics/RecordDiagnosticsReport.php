<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics;

/**
 * Markdown report builder for one record's diagnostics.
 *
 * The builder receives the already permission-filtered report; it never reads a source itself.
 * Every restricted section is named as omitted rather than silently dropped, so a copied report
 * cannot look complete when the reader's role hid a section.
 */
final class RecordDiagnosticsReport {
    /** @param array<string,mixed> $report */
    public static function markdown(array $report, string $issueDescription = ''): string {
        $identity = is_array($report['identity'] ?? null) ? $report['identity'] : array();
        $findings = is_array($report['findings'] ?? null) ? $report['findings'] : array();
        $state = is_array($report['state'] ?? null) ? $report['state'] : array();
        $expected = is_array($report['expected_actual'] ?? null) ? $report['expected_actual'] : array();
        $timeline = is_array($report['timeline'] ?? null) ? $report['timeline'] : array();
        $related = is_array($report['related'] ?? null) ? $report['related'] : array();
        $sources = is_array($report['sources'] ?? null) ? $report['sources'] : array();
        $omitted = is_array($report['omitted_sections'] ?? null) ? $report['omitted_sections'] : array();
        $attempts = is_array($report['attempts'] ?? null) ? $report['attempts'] : array();
        $issue = RecordDiagnosticsRedaction::issueDescription($issueDescription);

        $lines = array();
        $lines[] = '# ' . self::text((string) ($identity['type_label'] ?? 'Record')) . ' diagnostics · ' . self::text((string) ($identity['title'] ?? 'Record'));
        $lines[] = '';
        $lines[] = 'Strictly read-only record diagnostics. This report contains no command, retry, refresh, status change, attendance decision or availability change.';
        $lines[] = '';
        $lines[] = '- Record: `' . self::code((string) ($identity['title'] ?? '')) . '`';
        $lines[] = '- Record model: `' . self::code((string) ($identity['record_model'] ?? '')) . '`';
        $lines[] = '- State: **' . self::text((string) ($identity['state_label'] ?? 'unknown')) . '**';
        $lines[] = '- Evidence read at: `' . self::code((string) ($report['read_at'] ?? '')) . '` UTC';
        if (!empty($identity['term_label'])) $lines[] = '- Term: `' . self::code((string) $identity['term_label']) . '`';
        if (!empty($identity['student_name'])) $lines[] = '- Student: ' . self::text((string) $identity['student_name']);
        if (!empty($identity['teacher_name'])) $lines[] = '- Teacher: ' . self::text((string) $identity['teacher_name']);
        if (!empty($identity['course_name'])) $lines[] = '- Course: ' . self::text((string) $identity['course_name']);
        $lines[] = '';
        $lines[] = '> Redaction: contact values, credentials, message bodies and raw provider payloads are excluded. Amounts are shown only inside a permitted finance section.';
        $lines[] = '';

        $lines[] = '## Issue description (operator-provided)';
        if ($issue === '') {
            $lines[] = 'No issue description was provided.';
        } else {
            $lines[] = '> The operator-authored description below is bounded and redacted by the same record policy.';
            foreach (explode("\n", $issue) as $issueLine) {
                $issueLine = trim($issueLine);
                $lines[] = $issueLine === '' ? '>' : '> ' . self::text($issueLine);
            }
        }
        $lines[] = '';

        $lines[] = '## Findings (Confirmed / Inferred / Unknown)';
        if ($findings === array()) {
            $lines[] = '- No finding was produced. This is not a healthy result.';
        } else {
            foreach ($findings as $finding) {
                $lines[] = '- **' . self::text((string) ($finding['status_label'] ?? 'Unknown')) . '** · ' . self::text((string) ($finding['title'] ?? '')) . ': ' . self::text((string) ($finding['detail'] ?? '')) . ' _(source: `' . self::code((string) ($finding['source'] ?? '')) . '`)_';
            }
        }
        $lines[] = '';

        if ($attempts !== array()) {
            $lines[] = '## Attempts';
            $lines[] = '- Failed attempt recorded: ' . (!empty($attempts['failed']) ? 'yes' : 'no');
            $lines[] = '- Retry blocker recorded: ' . (!empty($attempts['retry_blocked']) ? ('yes' . (!empty($attempts['blocker_code']) ? ' (`' . self::code((string) $attempts['blocker_code']) . '`)' : '')) : 'no');
            $lines[] = '- Cleanup verified: ' . (!empty($attempts['cleanup_verified']) ? 'yes' : 'no');
            $lines[] = '- Recovery verified: ' . (!empty($attempts['recovery_verified']) ? 'yes' : 'no');
            $lines[] = '- Cleanup and recovery are separate facts. A verified cleanup never implies recovery.';
            if (!empty($attempts['activation_session_mismatch'])) {
                $lines[] = '- Historical request: session ' . (int) ($attempts['requested_session'] ?? 0) . ' selected canonical sequence ' . (int) ($attempts['selected_sequence'] ?? 0) . '.';
            }
            $lines[] = '';
        }

        $lines[] = '## Current state and dependencies';
        foreach (self::flattenState($state, '') as $row) {
            $lines[] = '- ' . self::text($row[0]) . ': ' . self::text($row[1]);
        }
        $lines[] = '';

        $lines[] = '## Expected vs actual';
        if ($expected === array()) {
            $lines[] = '- No expected/actual row was produced.';
        } else {
            foreach ($expected as $row) {
                $historical = !empty($row['historical']) ? ' (Historical evidence, kept as recorded)' : '';
                $lines[] = '- ' . self::text((string) ($row['field'] ?? '')) . ': expected ' . self::text((string) ($row['expected'] ?? '')) . '; actual ' . self::text((string) ($row['actual'] ?? '')) . ' — **' . self::text((string) ($row['state'] ?? '')) . '**' . $historical . ' _(source: `' . self::code((string) ($row['evidence'] ?? '')) . '`)_';
            }
        }
        $lines[] = '';

        $lines[] = '## Timeline';
        $lines[] = '> The timeline lists at most the most recent 50 audit events plus the stored domain events. The source section records the total audit count.';
        if ($timeline === array()) {
            $lines[] = '- No timeline event was read.';
        } else {
            foreach ($timeline as $event) {
                $lines[] = '- `' . self::code((string) ($event['occurred_at'] ?? '')) . '` · ' . self::text((string) ($event['label'] ?? $event['event'] ?? '')) . ' · ' . self::text((string) ($event['state'] ?? 'recorded')) . ' _(source: `' . self::code((string) ($event['source'] ?? '')) . '`)_';
            }
        }
        $lines[] = '';

        $lines[] = '## Related records';
        if ($related === array()) {
            $lines[] = '- No related record is available to this role.';
        } else {
            foreach ($related as $row) {
                $lines[] = '- ' . self::text((string) ($row['label'] ?? '')) . ': ' . self::text((string) ($row['value'] ?? '')) . (!empty($row['permitted']) ? ' — ' . self::text((string) ($row['url'] ?? '')) : ' — not available to this role');
            }
        }
        $lines[] = '';

        $lines[] = '## Source freshness and availability';
        if ($sources === array()) {
            $lines[] = '- No source state was recorded.';
        } else {
            foreach ($sources as $source) {
                $lines[] = '- ' . self::text((string) ($source['label'] ?? $source['key'] ?? '')) . ': **' . self::text((string) ($source['state'] ?? 'unavailable')) . '**; records ' . (int) ($source['records'] ?? 0) . '; read at `' . self::code((string) ($source['read_at'] ?? '')) . '`; data as of `' . self::code((string) ($source['data_as_of'] ?? '')) . '`' . (!empty($source['detail']) ? '; ' . self::text((string) $source['detail']) : '');
            }
        }
        $lines[] = '';
        if ($omitted !== array()) {
            $lines[] = '## Sections omitted';
            foreach ($omitted as $section) $lines[] = '- ' . self::text((string) $section) . ' (permission required; not included)';
            $lines[] = '';
        }
        $lines[] = 'End of report.';
        return implode("\n", $lines) . "\n";
    }

    /** @return list<array{0:string,1:string}> */
    private static function flattenState(array $state, string $prefix): array {
        $rows = array();
        foreach ($state as $key => $value) {
            if (is_array($value)) {
                if ($prefix === '' && in_array($key, array('dependencies'), true)) {
                    foreach ($value as $dependency) {
                        if (!is_array($dependency)) continue;
                        $rows[] = array((string) ($dependency['label'] ?? $key), (string) ($dependency['value'] ?? '') . ((string) ($dependency['state'] ?? '') !== '' ? ' (' . (string) $dependency['state'] . ')' : ''));
                    }
                    continue;
                }
                foreach (self::flattenState($value, $prefix === '' ? (string) $key : $prefix . ' / ' . $key) as $row) $rows[] = $row;
                continue;
            }
            if (is_bool($value)) $value = $value ? 'yes' : 'no';
            if ($value === null) $value = 'not recorded';
            $label = $prefix === '' ? (string) $key : $prefix . ' / ' . $key;
            $rows[] = array(ucfirst(str_replace('_', ' ', $label)), (string) $value);
        }
        return $rows;
    }

    private static function text(string $value): string {
        $value = str_replace(array("\r", "\n", '|'), array(' ', ' ', '/'), trim($value));
        return $value;
    }

    private static function code(string $value): string {
        return str_replace('`', "'", self::text($value));
    }
}
