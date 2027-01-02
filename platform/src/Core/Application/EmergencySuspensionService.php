<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * WordPress-facing emergency suspension authority (DZN-BCP-001).
 *
 * One audited option holds the append-only suspension history; every operator mutation is
 * capability-checked, validated and recorded in platform_audit_events. Worker-facing read helpers
 * fail safe when WordPress options are unavailable in isolated unit harnesses.
 */
final class EmergencySuspensionService {
    public const CAPABILITY = 'manage_options';
    private const AUDIT_TYPE = 'bcp_suspension';

    /** @return array{version:int,suspensions:array<int,array<string,mixed>>} */
    public static function state(): array {
        if (!function_exists('get_option')) return EmergencySuspensionPolicy::emptyState();
        try {
            $raw = get_option(EmergencySuspensionPolicy::OPTION, array());
        } catch (\Throwable) {
            return EmergencySuspensionPolicy::corruptState();
        }
        return EmergencySuspensionPolicy::normaliseState($raw);
    }

    /** @return array<string,mixed>|null */
    public static function active(): ?array {
        return EmergencySuspensionPolicy::activeSuspension(self::state());
    }

    public static function isActive(): bool {
        $state = self::state();
        return EmergencySuspensionPolicy::isCorrupt($state) || EmergencySuspensionPolicy::activeSuspension($state) !== null;
    }

    public static function intakePaused(): bool {
        return self::isActive();
    }

    public static function corrupt(): bool {
        return EmergencySuspensionPolicy::isCorrupt(self::state());
    }

    /** @return array{active:bool,suspension:?array<string,mixed>,grace_until_utc:?string,corrupt:bool,fail_closed:bool,state:array<string,mixed>} */
    public static function status(): array {
        $state = self::state();
        $active = EmergencySuspensionPolicy::activeSuspension($state);
        $corrupt = EmergencySuspensionPolicy::isCorrupt($state);
        return array(
            'active' => $active !== null || $corrupt,
            'suspension' => $active,
            'grace_until_utc' => EmergencySuspensionPolicy::latestGraceUntil($state),
            'corrupt' => $corrupt,
            'fail_closed' => $corrupt,
            'state' => $state,
        );
    }

    public static function occurrenceSuspended(?int $teacherId, string $startsAtUtc, string $endsAtUtc): bool {
        return EmergencySuspensionPolicy::occurrenceSuspended(self::state(), $teacherId, $startsAtUtc, $endsAtUtc);
    }

    /** Teacher-wide active protection without inferring a fixed scheduling horizon. */
    public static function teacherSuspended(?int $teacherId): bool {
        return EmergencySuspensionPolicy::teacherSuspended(self::state(), $teacherId);
    }

    public static function deadlinePassed(?string $deadlineUtc, ?string $nowUtc = null, bool $inclusive = true): bool {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
        return EmergencySuspensionPolicy::deadlinePassed(self::state(), $deadlineUtc, $now, $inclusive);
    }

    public static function effectiveDeadlineUtc(?string $deadlineUtc): ?string {
        if ($deadlineUtc === null || trim($deadlineUtc) === '') return null;
        $state = self::state();
        if (EmergencySuspensionPolicy::isCorrupt($state)) return null;
        if (EmergencySuspensionPolicy::activeSuspension($state) !== null) return null;
        $grace = EmergencySuspensionPolicy::latestGraceUntil($state);
        return $grace !== null && $grace > $deadlineUtc ? $grace : $deadlineUtc;
    }

    /**
     * SQL cutoff for reservation expiry: null means every active reservation is still capacity-
     * effective (active suspension or grace period), otherwise reservations must expire after the
     * returned UTC instant. Mirrors deadlinePassed() exactly.
     */
    public static function reservationExpiryCutoff(?string $nowUtc = null): ?string {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
        $state = self::state();
        if (EmergencySuspensionPolicy::isCorrupt($state)) return null;
        if (EmergencySuspensionPolicy::deadlinesDeferred($state, $now)) return null;
        return $now;
    }

    public static function deadlinesDeferred(?string $nowUtc = null): bool {
        return EmergencySuspensionPolicy::deadlinesDeferred(self::state(), $nowUtc ?? gmdate('Y-m-d H:i:s'));
    }

    public static function notificationsPaused(?string $nowUtc = null): bool {
        return EmergencySuspensionPolicy::notificationsPaused(self::state(), $nowUtc ?? gmdate('Y-m-d H:i:s'));
    }

    /** @return array{sql:string,args:array<int,int|string>} */
    public static function sqlProtectedExclusion(string $teacherColumn, string $startsColumn, string $endsColumn): array {
        return EmergencySuspensionPolicy::sqlProtectedExclusion(self::state(), $teacherColumn, $startsColumn, $endsColumn);
    }

    public static function proceedsToOffer(string $state, string $expiresAt, string $now): bool {
        if ($state === 'conflicted') return !self::deadlinePassed($expiresAt, $now);
        return $state === 'active' && !self::deadlinePassed($expiresAt, $now);
    }

    public static function continuationCapacityEffective(string $state, string $expiresAt, string $now): bool {
        return $state === 'active' && !self::deadlinePassed($expiresAt, $now);
    }

    /** @return array<string,mixed> */
    public static function start(int $actor, string $note): array {
        self::requireAuthority($actor);
        $note = self::note($note);
        return self::withMutationLock(static function () use ($actor, $note): array {
            $state = self::state();
            if (EmergencySuspensionPolicy::isCorrupt($state)) throw new \RuntimeException('bcp_state_corrupt');
            if (EmergencySuspensionPolicy::activeSuspension($state) !== null) throw new \InvalidArgumentException('bcp_suspension_already_active');
            $now = gmdate('Y-m-d H:i:s');
            $record = array(
                'id' => 'BCP-' . gmdate('Ymd\THis\Z', strtotime($now . ' UTC')) . '-' . bin2hex(random_bytes(4)),
                'started_at_utc' => $now,
                'started_by' => $actor,
                'start_note' => $note,
                'reopened_at_utc' => null,
                'reopened_by' => null,
                'reopen_note' => '',
                'grace_days' => EmergencySuspensionPolicy::DEFAULT_GRACE_DAYS,
                'grace_until_utc' => null,
                'exemptions' => array(),
            );
            $state['suspensions'][] = $record;
            $state['version'] = (int) $state['version'] + 1;
            self::persist($state, 'bcp_suspension.started', $actor, 'bcp_suspension_started', array(
                'suspension_id' => $record['id'], 'started_at_utc' => $now, 'note' => $note,
            ));
            return $record;
        });
    }

    /** @return array<string,mixed> */
    public static function exemptTeacher(int $actor, int $teacherId, string $note): array {
        self::requireAuthority($actor);
        $note = self::note($note);
        if ($teacherId < 1) throw new \InvalidArgumentException('bcp_teacher_required');
        return self::withMutationLock(static function () use ($actor, $teacherId, $note): array {
            $state = self::state();
            if (EmergencySuspensionPolicy::isCorrupt($state)) throw new \RuntimeException('bcp_state_corrupt');
            $index = self::activeIndex($state);
            if ($index === null) throw new \InvalidArgumentException('bcp_suspension_not_active');
            $key = (string) $teacherId;
            if (isset($state['suspensions'][$index]['exemptions'][$key])) throw new \InvalidArgumentException('bcp_teacher_already_exempt');
            $now = gmdate('Y-m-d H:i:s');
            $state['suspensions'][$index]['exemptions'][$key] = array(
                'teacher_id' => $teacherId,
                'authorised_by' => $actor,
                'authorised_at_utc' => $now,
                'note' => $note,
            );
            ksort($state['suspensions'][$index]['exemptions'], SORT_NUMERIC);
            $state['version'] = (int) $state['version'] + 1;
            self::persist($state, 'bcp_suspension.teacher_exempted', $actor, 'bcp_teacher_exempted', array(
                'suspension_id' => $state['suspensions'][$index]['id'], 'teacher_id' => $teacherId,
                'authorised_at_utc' => $now, 'note' => $note,
            ));
            return $state['suspensions'][$index]['exemptions'][$key];
        });
    }

    public static function removeExemption(int $actor, int $teacherId, string $note): void {
        self::requireAuthority($actor);
        $note = self::note($note);
        if ($teacherId < 1) throw new \InvalidArgumentException('bcp_teacher_required');
        self::withMutationLock(static function () use ($actor, $teacherId, $note): void {
            $state = self::state();
            if (EmergencySuspensionPolicy::isCorrupt($state)) throw new \RuntimeException('bcp_state_corrupt');
            $index = self::activeIndex($state);
            if ($index === null) throw new \InvalidArgumentException('bcp_suspension_not_active');
            $key = (string) $teacherId;
            if (!isset($state['suspensions'][$index]['exemptions'][$key])) throw new \InvalidArgumentException('bcp_teacher_not_exempt');
            unset($state['suspensions'][$index]['exemptions'][$key]);
            $state['version'] = (int) $state['version'] + 1;
            self::persist($state, 'bcp_suspension.teacher_exemption_removed', $actor, 'bcp_teacher_exemption_removed', array(
                'suspension_id' => $state['suspensions'][$index]['id'], 'teacher_id' => $teacherId,
                'note' => $note,
            ));
        });
    }

    /** @return array<string,mixed> */
    public static function reopen(int $actor, string $note, int $graceDays = EmergencySuspensionPolicy::DEFAULT_GRACE_DAYS): array {
        self::requireAuthority($actor);
        $note = self::note($note);
        $graceDays = max(EmergencySuspensionPolicy::MIN_GRACE_DAYS, min(EmergencySuspensionPolicy::MAX_GRACE_DAYS, $graceDays));
        return self::withMutationLock(static function () use ($actor, $note, $graceDays): array {
            $state = self::state();
            if (EmergencySuspensionPolicy::isCorrupt($state)) throw new \RuntimeException('bcp_state_corrupt');
            $index = self::activeIndex($state);
            if ($index === null) throw new \InvalidArgumentException('bcp_suspension_not_active');
            $now = gmdate('Y-m-d H:i:s');
            $graceUntil = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + $graceDays * 86400);
            $state['suspensions'][$index]['reopened_at_utc'] = $now;
            $state['suspensions'][$index]['reopened_by'] = $actor;
            $state['suspensions'][$index]['reopen_note'] = $note;
            $state['suspensions'][$index]['grace_days'] = $graceDays;
            $state['suspensions'][$index]['grace_until_utc'] = $graceUntil;
            $state['version'] = (int) $state['version'] + 1;
            self::persist($state, 'bcp_suspension.reopened', $actor, 'bcp_suspension_reopened', array(
                'suspension_id' => $state['suspensions'][$index]['id'], 'reopened_at_utc' => $now,
                'grace_days' => $graceDays, 'grace_until_utc' => $graceUntil, 'note' => $note,
            ));
            return $state['suspensions'][$index];
        });
    }

    /**
     * Serialise state mutations with a MySQL advisory lock so concurrent admin commands cannot
     * overwrite one another's history. Pure WordPress-free unit harnesses without update_option
     * may run the callback directly; a live WordPress options environment without a database
     * handle fails closed with bcp_storage_unavailable rather than mutating unserialised state.
     */
    private static function withMutationLock(callable $callback) {
        global $wpdb;
        $lockName = 'dzn_bcp_001_suspension_mutation';
        $locked = false;
        if (isset($wpdb) && is_object($wpdb) && isset($wpdb->dbh) && method_exists($wpdb, 'get_var') && method_exists($wpdb, 'prepare')) {
            $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $lockName, 5));
            if ($result === false || $result === null) throw new \RuntimeException('bcp_storage_unavailable');
            if ((string) $result !== '1') throw new \RuntimeException('bcp_mutation_busy');
            $locked = true;
        } elseif (function_exists('update_option')) {
            // A live WordPress options environment without a database handle cannot serialise
            // concurrent state mutations; fail closed instead of silently skipping the lock.
            throw new \RuntimeException('bcp_storage_unavailable');
        }
        try {
            return $callback();
        } finally {
            if ($locked) {
                try { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName)); }
                catch (\Throwable) {}
            }
        }
    }

    private static function activeIndex(array $state): ?int {
        for ($i = count($state['suspensions']) - 1; $i >= 0; $i--) {
            if ($state['suspensions'][$i]['reopened_at_utc'] === null) return $i;
        }
        return null;
    }

    private static function requireAuthority(int $actor): void {
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        if (function_exists('current_user_can') && !current_user_can(self::CAPABILITY)) throw new \RuntimeException('Unauthorized');
    }

    private static function note(string $note): string {
        $text = trim(strip_tags($note));
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';
        if (mb_strlen($text) < 3) throw new \InvalidArgumentException('bcp_note_required');
        return mb_substr($text, 0, 500);
    }

    private static function persist(array $state, string $eventType, int $actor, string $reasonCode, array $detail): void {
        if (!function_exists('update_option')) throw new \RuntimeException('bcp_storage_unavailable');
        $previous = self::state();
        try {
            $saved = update_option(EmergencySuspensionPolicy::OPTION, $state, false);
        } catch (\Throwable) {
            throw new \RuntimeException('bcp_state_persist_failed');
        }
        if ($saved === false) throw new \RuntimeException('bcp_state_persist_failed');
        if (!self::audit($eventType, $actor, $reasonCode, $detail)) {
            try { update_option(EmergencySuspensionPolicy::OPTION, $previous, false); } catch (\Throwable) {}
            throw new \RuntimeException('bcp_audit_unavailable');
        }
    }

    private static function audit(string $eventType, int $actor, string $reasonCode, array $detail): bool {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) return false;
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($detail, JSON_UNESCAPED_SLASHES) : json_encode($detail, JSON_UNESCAPED_SLASHES);
        try {
            $result = $wpdb->insert($wpdb->prefix . 'dzn_platform_audit_events', array(
                'aggregate_type' => self::AUDIT_TYPE,
                'aggregate_id' => 0,
                'event_type' => $eventType,
                'actor_type' => 'administrator',
                'actor_id' => $actor,
                'reason_code' => $reasonCode,
                'safe_detail' => is_string($encoded) ? mb_substr($encoded, 0, 1000) : null,
                'idempotency_key' => hash('sha256', $eventType . ':' . $actor . ':' . bin2hex(random_bytes(16))),
                'occurred_at' => gmdate('Y-m-d H:i:s'),
            ));
        } catch (\Throwable) {
            return false;
        }
        return $result !== false;
    }
}
