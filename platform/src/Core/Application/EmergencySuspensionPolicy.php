<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Pure emergency business-continuity suspension policy (DZN-BCP-001).
 *
 * WordPress-free so the same rules can be unit-tested and applied by every worker. The academy-wide
 * suspension is stored as an append-only history of bounded intervals with individually authorised
 * teacher exemptions. Payment/enrolment deadlines deferred by a suspension remain protected for at
 * least the configured grace period (minimum seven days) after reopening.
 */
final class EmergencySuspensionPolicy {
    public const OPTION = 'dzn_bcp_001_suspension';
    public const MIN_GRACE_DAYS = 7;
    public const MAX_GRACE_DAYS = 90;
    public const DEFAULT_GRACE_DAYS = 7;

    /** @return array{version:int,suspensions:array<int,array<string,mixed>>} */
    public static function emptyState(): array {
        return array('version' => 0, 'suspensions' => array());
    }

    /** Fail-closed marker for unreadable or malformed suspension storage. */
    public static function corruptState(): array {
        return array('version' => 0, 'suspensions' => array(), 'corrupt' => true);
    }

    public static function isCorrupt(array $state): bool {
        return !empty($state['corrupt']);
    }

    /**
     * Normalise persisted option data. Missing storage is the normal inactive default. Any
     * malformed stored structure marks the state corrupt so every protection fails closed instead
     * of silently disabling protection.
     */
    public static function normaliseState($raw): array {
        $state = self::emptyState();
        if ($raw === null || $raw === array()) return $state;
        if (!is_array($raw)) return self::corruptState();
        $corrupt = !empty($raw['corrupt']);
        if (!isset($raw['suspensions']) || !is_array($raw['suspensions'])) return self::corruptState();
        if (isset($raw['version']) && !is_numeric($raw['version'])) $corrupt = true;
        $state['version'] = isset($raw['version']) && is_numeric($raw['version']) ? max(0, (int) $raw['version']) : 0;
        $rows = $raw['suspensions'];
        foreach ($rows as $row) {
            if (!is_array($row)) { $corrupt = true; continue; }
            $id = isset($row['id']) && is_scalar($row['id']) ? trim((string) $row['id']) : '';
            $started = isset($row['started_at_utc']) ? self::utc($row['started_at_utc']) : null;
            if ($id === '' || $started === null) { $corrupt = true; continue; }
            $rawReopened = isset($row['reopened_at_utc']) && $row['reopened_at_utc'] !== null && $row['reopened_at_utc'] !== ''
                ? self::utc($row['reopened_at_utc']) : null;
            if (isset($row['reopened_at_utc']) && $row['reopened_at_utc'] !== null && $row['reopened_at_utc'] !== '' && $rawReopened === null) {
                $corrupt = true;
            }
            $reopened = $rawReopened;
            if ($reopened !== null && $reopened < $started) { $corrupt = true; continue; }
            $graceDays = self::DEFAULT_GRACE_DAYS;
            if (isset($row['grace_days'])) {
                if (!is_numeric($row['grace_days'])) {
                    $corrupt = true;
                } else {
                    $graceDays = max(self::MIN_GRACE_DAYS, min(self::MAX_GRACE_DAYS, (int) $row['grace_days']));
                }
            }
            $graceUntil = isset($row['grace_until_utc']) && $row['grace_until_utc'] !== null && $row['grace_until_utc'] !== ''
                ? self::utc($row['grace_until_utc']) : null;
            if (isset($row['grace_until_utc']) && $row['grace_until_utc'] !== null && $row['grace_until_utc'] !== '' && $graceUntil === null) {
                $corrupt = true;
            }
            if ($reopened === null) $graceUntil = null;
            $exemptions = array();
            if (isset($row['exemptions']) && !is_array($row['exemptions'])) {
                $corrupt = true;
            }
            $rawExemptions = isset($row['exemptions']) && is_array($row['exemptions']) ? $row['exemptions'] : array();
            foreach ($rawExemptions as $key => $exemption) {
                if (!is_array($exemption)) { $corrupt = true; continue; }
                $teacherId = isset($exemption['teacher_id']) && is_numeric($exemption['teacher_id'])
                    ? (int) $exemption['teacher_id']
                    : (is_numeric($key) ? (int) $key : 0);
                if ($teacherId < 1) { $corrupt = true; continue; }
                $authorisedAt = isset($exemption['authorised_at_utc']) ? self::utc($exemption['authorised_at_utc']) : null;
                if ($authorisedAt === null) { $corrupt = true; continue; }
                $exemptions[(string) $teacherId] = array(
                    'teacher_id' => $teacherId,
                    'authorised_by' => isset($exemption['authorised_by']) && is_numeric($exemption['authorised_by']) ? (int) $exemption['authorised_by'] : 0,
                    'authorised_at_utc' => $authorisedAt,
                    'note' => self::plain($exemption['note'] ?? '', 500),
                );
            }
            ksort($exemptions, SORT_NUMERIC);
            $state['suspensions'][] = array(
                'id' => substr($id, 0, 64),
                'started_at_utc' => $started,
                'started_by' => isset($row['started_by']) && is_numeric($row['started_by']) ? (int) $row['started_by'] : 0,
                'start_note' => self::plain($row['start_note'] ?? '', 500),
                'reopened_at_utc' => $reopened,
                'reopened_by' => isset($row['reopened_by']) && is_numeric($row['reopened_by']) ? (int) $row['reopened_by'] : null,
                'reopen_note' => self::plain($row['reopen_note'] ?? '', 500),
                'grace_days' => $graceDays,
                'grace_until_utc' => $graceUntil,
                'exemptions' => $exemptions,
            );
        }
        if ($corrupt) $state['corrupt'] = true;
        return $state;
    }

    /** @return array<string,mixed>|null */
    public static function activeSuspension(array $state): ?array {
        $state = self::normaliseState($state);
        for ($i = count($state['suspensions']) - 1; $i >= 0; $i--) {
            if ($state['suspensions'][$i]['reopened_at_utc'] === null) return $state['suspensions'][$i];
        }
        return null;
    }

    /** Latest grace boundary across reopened suspensions (maximum, never shortened). */
    public static function latestGraceUntil(array $state): ?string {
        $state = self::normaliseState($state);
        $latest = null;
        foreach ($state['suspensions'] as $suspension) {
            $grace = $suspension['grace_until_utc'];
            if (is_string($grace) && $grace !== '' && ($latest === null || $grace > $latest)) $latest = $grace;
        }
        return $latest;
    }

    /** @param array<string,mixed> $suspension */
    public static function isTeacherExempt(array $suspension, int $teacherId): bool {
        if ($teacherId < 1) return false;
        return isset($suspension['exemptions'][(string) $teacherId]) && is_array($suspension['exemptions'][(string) $teacherId]);
    }

    /**
     * True while any non-reopened suspension protects this Teacher. Corrupt storage fails closed.
     * Reopened historical suspensions no longer block new or future occurrences for that Teacher.
     */
    public static function teacherSuspended(array $state, ?int $teacherId): bool {
        $normalized = self::normaliseState($state);
        if (self::isCorrupt($normalized)) return true;
        foreach ($normalized['suspensions'] as $suspension) {
            if (self::isTeacherExempt($suspension, (int) $teacherId)) continue;
            if ($suspension['reopened_at_utc'] === null) return true;
        }
        return false;
    }

    /**
     * An occurrence is protected when its interval intersects any suspension interval and its
     * Teacher was not individually exempted for that suspension.
     */
    public static function occurrenceSuspended(array $state, ?int $teacherId, string $startsAtUtc, string $endsAtUtc): bool {
        $starts = self::utc($startsAtUtc);
        $ends = self::utc($endsAtUtc);
        if ($starts === null || $ends === null || $ends <= $starts) return false;
        $normalized = self::normaliseState($state);
        if (self::isCorrupt($normalized)) return true;
        foreach ($normalized['suspensions'] as $suspension) {
            if (self::isTeacherExempt($suspension, (int) $teacherId)) continue;
            if ($ends <= $suspension['started_at_utc']) continue;
            if ($suspension['reopened_at_utc'] !== null && $starts >= $suspension['reopened_at_utc']) continue;
            return true;
        }
        return false;
    }

    /**
     * Deadline deferral: no deadline expires during an active suspension; after reopening the
     * effective deadline is the later of the stored deadline and the latest grace boundary.
     */
    public static function deadlinePassed(array $state, ?string $deadlineUtc, string $nowUtc, bool $inclusive = true): bool {
        $deadline = $deadlineUtc === null ? null : self::utc($deadlineUtc);
        $now = self::utc($nowUtc);
        if ($deadline === null || $now === null) return false;
        $normalized = self::normaliseState($state);
        if (self::isCorrupt($normalized)) return false;
        if (self::activeSuspension($normalized) !== null) return false;
        $effective = $deadline;
        $grace = self::latestGraceUntil($normalized);
        if ($grace !== null && $grace > $effective) $effective = $grace;
        return $inclusive ? $now >= $effective : $now > $effective;
    }

    /** Payment/enrolment deadlines are deferred while active and until the latest grace boundary. */
    public static function deadlinesDeferred(array $state, string $nowUtc): bool {
        $normalized = self::normaliseState($state);
        if (self::isCorrupt($normalized)) return true;
        if (self::activeSuspension($normalized) !== null) return true;
        $grace = self::latestGraceUntil($normalized);
        $now = self::utc($nowUtc);
        return $grace !== null && $now !== null && $now < $grace;
    }

    /** Renewal/deadline notices pause during an active suspension and through its grace period. */
    public static function notificationsPaused(array $state, string $nowUtc): bool {
        $normalized = self::normaliseState($state);
        if (self::isCorrupt($normalized)) return true;
        if (self::activeSuspension($normalized) !== null) return true;
        $grace = self::latestGraceUntil($normalized);
        $now = self::utc($nowUtc);
        return $grace !== null && $now !== null && $now < $grace;
    }

    /**
     * SQL fragment excluding protected occurrences from bounded candidate queries. The caller
     * supplies trusted internal column references; placeholders are merged into prepared args.
     *
     * @return array{sql:string,args:array<int,int|string>}
     */
    public static function sqlProtectedExclusion(array $state, string $teacherColumn, string $startsColumn, string $endsColumn): array {
        foreach (array($teacherColumn, $startsColumn, $endsColumn) as $identifier) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/D', $identifier) !== 1) {
                throw new \InvalidArgumentException('bcp_suspension_sql_identifier_invalid');
            }
        }
        $normalized = self::normaliseState($state);
        if (self::isCorrupt($normalized)) return array('sql' => ' AND 1=0', 'args' => array());
        $clauses = array();
        $args = array();
        foreach ($normalized['suspensions'] as $suspension) {
            $exemptIds = array();
            foreach ($suspension['exemptions'] as $teacherId => $unused) $exemptIds[] = (int) $teacherId;
            $teacherCondition = '1=1';
            if ($exemptIds !== array()) {
                $teacherCondition = $teacherColumn . ' NOT IN (' . implode(',', array_fill(0, count($exemptIds), '%d')) . ')';
                $args = array_merge($args, $exemptIds);
            }
            $windowCondition = $endsColumn . ' > %s';
            $args[] = $suspension['started_at_utc'];
            if ($suspension['reopened_at_utc'] !== null) {
                $windowCondition .= ' AND ' . $startsColumn . ' < %s';
                $args[] = $suspension['reopened_at_utc'];
            }
            $clauses[] = '(' . $teacherCondition . ' AND ' . $windowCondition . ')';
        }
        if ($clauses === array()) return array('sql' => '', 'args' => array());
        return array('sql' => ' AND NOT (' . implode(' OR ', $clauses) . ')', 'args' => $args);
    }

    public static function utc($value): ?string {
        $text = trim((string) ($value ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $text) !== 1) return null;
        $ts = strtotime($text . ' UTC');
        if ($ts === false || gmdate('Y-m-d H:i:s', $ts) !== $text) return null;
        return $text;
    }

    private static function plain($value, int $max): string {
        $text = trim(strip_tags((string) ($value ?? '')));
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';
        return mb_substr($text, 0, $max);
    }
}
