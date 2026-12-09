<?php
namespace Delnavazan\Platform\Portals;

/**
 * One short-lived, operator-owned Support View session.
 *
 * A Support View is not a login and never swaps identity: the administrator
 * keeps their own WordPress session and the target keeps theirs. The session is
 * a server-side transient keyed to the acting administrator, so it expires by
 * itself, can be ended explicitly, and can never be inherited by another user.
 *
 * The target user id is resolved from the canonical active principal link; the
 * read path then renders the target's portal through
 * {@see SupportViewPrincipalResolver}. Every write path in the platform still
 * resolves the ordinary principal and therefore refuses while this session is
 * active (see PortalPrincipalResolver).
 */
final class SupportViewSessionService {
    public const CAPABILITY = 'manage_options';
    public const TTL_SECONDS = 1800;
    public const KIND_STUDENT = 'student';
    public const KIND_TEACHER = 'teacher';

    private const TRANSIENT_PREFIX = 'dzn_support_view_';
    private const AUDIT_AGGREGATE = 'support_view';

    /** @return array<int,string> */
    public static function kinds(): array {
        return array(self::KIND_STUDENT, self::KIND_TEACHER);
    }

    /**
     * Start (or replace) the acting administrator's support session.
     *
     * @return array<string,mixed> the stored context
     */
    public static function start(string $kind, int $principalId, string $returnUrl = ''): array {
        $actorId = (int) get_current_user_id();
        if ($actorId < 1) throw new \InvalidArgumentException('portal_principal_required');
        if (!current_user_can(self::CAPABILITY)) throw new \InvalidArgumentException('support_view_not_permitted');
        $kind = sanitize_key($kind);
        if (!in_array($kind, self::kinds(), true) || $principalId < 1) throw new \InvalidArgumentException('support_view_target_invalid');

        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $table = $p . ($kind === self::KIND_TEACHER ? 'teachers' : 'students');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id,display_name,uid,reference_code FROM {$table} WHERE id=%d AND status='active' AND archived_at IS NULL LIMIT 1",
            $principalId
        ));
        if (!$row || trim((string) ($row->uid ?? '')) === '' || trim((string) ($row->reference_code ?? '')) === '') {
            throw new \InvalidArgumentException('support_view_target_invalid');
        }

        $linkTable = $p . ($kind === self::KIND_TEACHER ? 'teacher_principal_links' : 'student_principal_links');
        $linkSql = "SELECT wordpress_user_id FROM {$linkTable} WHERE " . ($kind === self::KIND_TEACHER ? 'teacher_id' : 'student_id') . "=%d AND status='active' AND revoked_at IS NULL"
            . ($kind === self::KIND_STUDENT ? ' AND active_slot=1' : '');
        $linked = array_map('intval', (array) $wpdb->get_col($wpdb->prepare($linkSql, $principalId)));
        $linked = array_values(array_filter($linked, static fn(int $id): bool => $id > 0));
        if (!$linked) throw new \InvalidArgumentException('support_view_target_not_linked');
        if (count($linked) !== 1) throw new \InvalidArgumentException('support_view_target_ambiguous');
        $targetUserId = $linked[0];
        if ($targetUserId === $actorId) throw new \InvalidArgumentException('support_view_self');

        $now = time();
        $context = array(
            'reference' => 'DZNSUP-' . strtoupper(bin2hex(random_bytes(6))),
            'actor_id' => $actorId,
            'kind' => $kind,
            'principal_id' => $principalId,
            'target_user_id' => $targetUserId,
            'display_name' => trim((string) ($row->display_name ?? '')),
            'reference_code' => (string) $row->reference_code,
            'return_url' => $returnUrl,
            'started_at' => $now,
            'expires_at' => $now + self::TTL_SECONDS,
        );
        set_transient(self::key($actorId), $context, self::TTL_SECONDS);
        self::audit('support_view.started', $context, array());
        return $context;
    }

    /**
     * The acting administrator's live support context, or null.
     *
     * Fails closed: an expired session, a removed capability or a malformed
     * value is deleted rather than trusted.
     *
     * @return array<string,mixed>|null
     */
    public static function context(): ?array {
        if (!function_exists('get_current_user_id') || !function_exists('get_transient') || !function_exists('current_user_can')) return null;
        $actorId = (int) get_current_user_id();
        if ($actorId < 1) return null;
        $key = self::key($actorId);
        $context = get_transient($key);
        if (!is_array($context) || (int) ($context['actor_id'] ?? 0) !== $actorId) {
            if (is_array($context)) delete_transient($key);
            return null;
        }
        if ((int) ($context['expires_at'] ?? 0) <= time()) {
            delete_transient($key);
            self::audit('support_view.expired', $context, array());
            return null;
        }
        if (!current_user_can(self::CAPABILITY)) {
            delete_transient($key);
            self::audit('support_view.revoked', $context, array());
            return null;
        }
        return $context;
    }

    public static function isActiveForCurrentUser(): bool {
        try {
            return self::context() !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @param array<string,mixed>|null $context */
    public static function end(?array $context = null): void {
        $actorId = (int) get_current_user_id();
        $context ??= ($actorId > 0 ? self::context() : null);
        if ($actorId > 0) delete_transient(self::key($actorId));
        if (is_array($context)) self::audit('support_view.ended', $context, array());
    }

    /** Record one portal screen opened during the session, once per session. */
    public static function recordScreen(string $screen): void {
        $context = self::context();
        if ($context === null) return;
        $screen = sanitize_key($screen);
        if ($screen === '') return;
        self::audit('support_view.screen', $context, array('screen' => $screen));
    }

    /** @param array<string,mixed> $context */
    public static function remainingSeconds(array $context): int {
        return max(0, (int) ($context['expires_at'] ?? 0) - time());
    }

    /** @param array<string,mixed> $context */
    public static function resolver(array $context): SupportViewPrincipalResolver {
        return new SupportViewPrincipalResolver(
            (int) ($context['target_user_id'] ?? 0),
            (string) ($context['kind'] ?? ''),
            (int) ($context['principal_id'] ?? 0)
        );
    }

    private static function key(int $actorId): string {
        return self::TRANSIENT_PREFIX . $actorId;
    }

    /**
     * @param array<string,mixed> $context
     * @param array<string,mixed> $detail
     */
    private static function audit(string $event, array $context, array $detail): void {
        try {
            global $wpdb;
            $table = $wpdb->prefix . 'dzn_platform_audit_events';
            $detail = array_merge(array(
                'kind' => (string) ($context['kind'] ?? ''),
                'principal_id' => (int) ($context['principal_id'] ?? 0),
                'target_user_id' => (int) ($context['target_user_id'] ?? 0),
                'reference' => (string) ($context['reference'] ?? ''),
            ), $detail);
            $key = hash('sha256', implode('|', array(
                self::AUDIT_AGGREGATE,
                $event,
                (string) ($context['reference'] ?? ''),
                (string) ($detail['screen'] ?? ''),
            )));
            $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE idempotency_key=%s", $key));
            if ($existing !== null) return;
            $wpdb->insert($table, array(
                'aggregate_type' => self::AUDIT_AGGREGATE,
                'aggregate_id' => max(1, (int) ($context['principal_id'] ?? 1)),
                'event_type' => $event,
                'actor_type' => 'user',
                'actor_id' => (int) ($context['actor_id'] ?? 0),
                'reason_code' => 'administrator_support_view',
                'safe_detail' => wp_json_encode($detail),
                'idempotency_key' => $key,
                'occurred_at' => gmdate('Y-m-d H:i:s'),
            ));
        } catch (\Throwable $e) {
            // Audit must never break the read-only support surface.
        }
    }
}
