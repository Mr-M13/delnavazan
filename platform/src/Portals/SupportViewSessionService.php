<?php
namespace Delnavazan\Platform\Portals;

/**
 * One short-lived administrator Support View: a real, read-only sign-in.
 *
 * The view is a genuine WordPress session for the target person — that is what
 * makes it show exactly what they see — but it is entered only by the claimed
 * owner account, it expires by itself, and every state-changing request is
 * refused while it lasts (see SupportViewRequestGuard). The operator's own
 * identity is kept in a short-lived server-side record keyed by a random token,
 * delivered in an HMAC-signed cookie, so Exit can restore the operator's session
 * without a password prompt.
 *
 * The target keeps their own session: this browser holds a separate session
 * token, and exiting destroys only that token.
 */
final class SupportViewSessionService {
    public const CAPABILITY = 'manage_options';
    public const TTL_SECONDS = 1800;
    public const KIND_STUDENT = 'student';
    public const KIND_TEACHER = 'teacher';
    /** A view starts read-only and stays that way unless the owner deliberately lifts it. */
    public const MODE_READ_ONLY = 'read_only';
    public const MODE_FULL = 'full';

    /** The single WordPress account allowed to open a Support View. */
    public const OWNER_OPTION = 'dzn_support_view_owner_user_id';

    private const COOKIE = 'dzn_support_view_session';
    private const TRANSIENT_PREFIX = 'dzn_support_switch_';
    private const AUDIT_AGGREGATE = 'support_view';
    /** The cookie outlives the view slightly so Exit still restores the operator. */
    private const COOKIE_GRACE = 300;
    /** Distinguishes two writes of the same action inside one request. */
    private static int $writeSeq = 0;

    /** @return array<int,string> */
    public static function kinds(): array {
        return array(self::KIND_STUDENT, self::KIND_TEACHER);
    }

    /** The claimed owner, or 0 while the first administrator has not claimed it. */
    public static function ownerUserId(): int {
        if (!function_exists('get_option')) return 0;
        return (int) get_option(self::OWNER_OPTION, 0);
    }

    /** Whether the current account may open a Support View: administrator and owner. */
    public static function canStart(): bool {
        if (!function_exists('current_user_can') || !current_user_can(self::CAPABILITY)) return false;
        if (!function_exists('get_current_user_id')) return false;
        $actorId = (int) get_current_user_id();
        if ($actorId < 1) return false;
        $owner = self::ownerUserId();
        return $owner < 1 || $owner === $actorId;
    }

    /**
     * Sign this browser in as the target person and remember the operator.
     *
     * @return array<string,mixed> the stored context
     */
    public static function start(string $kind, int $principalId, string $returnUrl = ''): array {
        // One browser holds one view: close the previous one before switching
        // again, so no target session token is left behind.
        if (self::context() !== null) self::end();
        $actorId = (int) get_current_user_id();
        if ($actorId < 1) throw new \InvalidArgumentException('portal_principal_required');
        if (!current_user_can(self::CAPABILITY)) throw new \InvalidArgumentException('support_view_not_permitted');
        $owner = self::ownerUserId();
        if ($owner > 0 && $owner !== $actorId) throw new \InvalidArgumentException('support_view_not_owner');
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

        // The first administrator to open the view claims it, and only that
        // account can open or close one afterwards.
        if ($owner < 1 && function_exists('update_option')) update_option(self::OWNER_OPTION, $actorId, false);

        $now = time();
        $context = array(
            'reference' => 'DZNSUP-' . strtoupper(bin2hex(random_bytes(6))),
            'token' => bin2hex(random_bytes(32)),
            'actor_id' => $actorId,
            'kind' => $kind,
            'principal_id' => $principalId,
            'target_user_id' => $targetUserId,
            'display_name' => trim((string) ($row->display_name ?? '')),
            'reference_code' => (string) $row->reference_code,
            'return_url' => $returnUrl,
            'started_at' => $now,
            'expires_at' => $now + self::TTL_SECONDS,
            'mode' => self::MODE_READ_ONLY,
        );
        set_transient(self::key($context['token']), $context, self::TTL_SECONDS + self::COOKIE_GRACE);
        self::writeCookie($context);
        self::switchSession($targetUserId);
        self::audit('support_view.started', $context, array());
        return $context;
    }

    /**
     * The live Support View context of this browser, or null.
     *
     * The token comes from a signed cookie and is matched against the
     * server-side record, so a browser that was never switched can never
     * present one.
     *
     * @return array<string,mixed>|null
     */
    public static function context(): ?array {
        if (!function_exists('get_transient')) return null;
        $cookie = self::readCookie();
        if ($cookie === null) return null;
        $context = get_transient(self::key($cookie['token']));
        if (!is_array($context)) return null;
        if (!hash_equals((string) ($context['token'] ?? ''), $cookie['token'])) return null;
        if ((int) ($context['actor_id'] ?? 0) !== $cookie['actor']) return null;
        if ((int) ($context['expires_at'] ?? 0) <= time()) return null;
        // The real WordPress session must still be the person being viewed. If it
        // is the operator (or nobody), the view is over: report no context so the
        // request guard restores the operator instead of blocking their admin.
        if (function_exists('get_current_user_id') && (int) get_current_user_id() !== (int) ($context['target_user_id'] ?? 0)) return null;
        return $context;
    }

    public static function isActiveForCurrentUser(): bool {
        try {
            return self::context() !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Whether this browser carries a signed but possibly expired switch cookie. */
    public static function hasSwitchCookie(): bool {
        return self::readCookie() !== null;
    }

    /**
     * Leave the view and restore the operator's own session.
     *
     * @param array<string,mixed>|null $context
     */
    public static function end(?array $context = null): void {
        $context ??= self::context();
        if (!is_array($context)) {
            self::clearCookie();
            return;
        }
        delete_transient(self::key((string) ($context['token'] ?? '')));
        self::clearCookie();
        self::restoreActor((int) ($context['actor_id'] ?? 0));
        self::audit('support_view.ended', $context, array());
    }

    /**
     * Recover a browser whose switch record is gone: restore the operator and
     * drop the stale cookie. Returns true when a cookie was found.
     */
    public static function recover(): bool {
        $cookie = self::readCookie();
        if ($cookie === null) return false;
        $context = get_transient(self::key($cookie['token']));
        if (is_array($context)) {
            delete_transient(self::key($cookie['token']));
            self::audit('support_view.expired', $context, array());
        }
        self::clearCookie();
        self::restoreActor((int) $cookie['actor']);
        return true;
    }

    /** Record one portal screen opened during the session, once per session. */
    public static function recordScreen(string $screen): void {
        $context = self::context();
        if ($context === null) return;
        $screen = sanitize_key($screen);
        if ($screen === '') return;
        self::audit('support_view.screen', $context, array('screen' => $screen));
    }

    /** Record a refused state-changing request so the audit shows what was attempted. */
    public static function recordBlocked(string $attempt): void {
        $context = self::context();
        if ($context === null) return;
        $attempt = substr((string) preg_replace('/[^a-z0-9:_\-\.]/i', '', $attempt), 0, 64);
        if ($attempt === '') return;
        self::audit('support_view.blocked', $context, array('screen' => $attempt));
    }

    /** Record a state-changing request that full access allowed through. */
    public static function recordWrite(string $attempt): void {
        $context = self::context();
        if ($context === null) return;
        $attempt = substr((string) preg_replace('/[^a-z0-9:_\-\.]/i', '', $attempt), 0, 64);
        if ($attempt === '') return;
        // A write is an event, not a state: every occurrence gets its own audit row
        // even when the same action is retried.
        self::$writeSeq++;
        self::audit('support_view.write', $context, array('screen' => $attempt, 'seq' => microtime(true) . ':' . self::$writeSeq));
    }

    /** @param array<string,mixed> $context */
    public static function mode(array $context): string {
        return (string) ($context['mode'] ?? '') === self::MODE_FULL ? self::MODE_FULL : self::MODE_READ_ONLY;
    }

    /** @param array<string,mixed> $context */
    public static function isFull(array $context): bool {
        return self::mode($context) === self::MODE_FULL;
    }

    /**
     * Lift or restore the read-only boundary for the live view.
     *
     * @param array<string,mixed>|null $context
     * @return array<string,mixed>|null
     */
    public static function setMode(string $mode, ?array $context = null): ?array {
        $context ??= self::context();
        if (!is_array($context)) return null;
        $mode = $mode === self::MODE_FULL ? self::MODE_FULL : self::MODE_READ_ONLY;
        $context['mode'] = $mode;
        set_transient(self::key((string) ($context['token'] ?? '')), $context, max(1, (int) ($context['expires_at'] ?? 0) - time()) + self::COOKIE_GRACE);
        self::audit($mode === self::MODE_FULL ? 'support_view.full_access' : 'support_view.read_only', $context, array());
        return $context;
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

    // ------------------------------------------------------------------ session

    /** Make this browser's WordPress session the target person's. */
    private static function switchSession(int $userId): void {
        if (!function_exists('wp_set_auth_cookie')) return;
        if (function_exists('wp_set_current_user')) wp_set_current_user($userId);
        wp_set_auth_cookie($userId, false, function_exists('is_ssl') ? (bool) is_ssl() : false);
    }

    /**
     * Sign the browser back in as the operator. The target's session token
     * created for this view is destroyed; the person's other sessions are not
     * touched.
     */
    private static function restoreActor(int $actorId): void {
        if ($actorId < 1 || !function_exists('wp_set_auth_cookie')) return;
        if (function_exists('get_current_user_id') && (int) get_current_user_id() !== $actorId && function_exists('wp_destroy_current_session')) {
            wp_destroy_current_session();
        }
        if (function_exists('wp_set_current_user')) wp_set_current_user($actorId);
        wp_set_auth_cookie($actorId, false, function_exists('is_ssl') ? (bool) is_ssl() : false);
    }

    // ------------------------------------------------------------------- cookie

    /** @param array<string,mixed> $context */
    private static function writeCookie(array $context): void {
        // The cookie outlives the view by the grace window so a browser that comes
        // back after expiry can still be recognised and signed back in as the
        // operator instead of being left as the person.
        $expires = (int) ($context['expires_at'] ?? 0) + self::COOKIE_GRACE;
        $value = self::sign((string) ($context['token'] ?? ''), (int) ($context['actor_id'] ?? 0), $expires);
        if ($value === '') return;
        self::storeCookie($value, $expires);
    }

    /** @return array{token:string,actor:int,expires:int}|null */
    private static function readCookie(): ?array {
        $raw = isset($_COOKIE[self::COOKIE]) ? (string) $_COOKIE[self::COOKIE] : '';
        if ($raw === '') return null;
        $parts = explode('.', $raw);
        if (count($parts) !== 4) return null;
        $token = (string) $parts[0];
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        $actor = (int) $parts[1];
        $expires = (int) $parts[2];
        if ($actor < 1 || $expires < 1) return null;
        $expected = self::signature($token, $actor, $expires);
        if ($expected === '' || !hash_equals($expected, (string) $parts[3])) return null;
        return array('token' => $token, 'actor' => $actor, 'expires' => $expires);
    }

    private static function clearCookie(): void {
        unset($_COOKIE[self::COOKIE]);
        if (!function_exists('setcookie')) return;
        $options = array(
            'expires' => time() - 3600,
            'path' => defined('COOKIE_PATH') ? (string) COOKIE_PATH : '/',
            'secure' => function_exists('is_ssl') ? (bool) is_ssl() : false,
            'httponly' => true,
            'samesite' => 'Lax',
        );
        if (defined('COOKIE_DOMAIN') && COOKIE_DOMAIN) $options['domain'] = (string) COOKIE_DOMAIN;
        @setcookie(self::COOKIE, '', $options);
    }

    private static function storeCookie(string $value, int $expires): void {
        // Keep the value readable in this request so the redirect target and
        // the guard see the same session the browser is about to receive.
        $_COOKIE[self::COOKIE] = $value;
        if (!function_exists('setcookie')) return;
        $options = array(
            'expires' => $expires,
            'path' => defined('COOKIE_PATH') ? (string) COOKIE_PATH : '/',
            'secure' => function_exists('is_ssl') ? (bool) is_ssl() : false,
            'httponly' => true,
            'samesite' => 'Lax',
        );
        if (defined('COOKIE_DOMAIN') && COOKIE_DOMAIN) $options['domain'] = (string) COOKIE_DOMAIN;
        @setcookie(self::COOKIE, $value, $options);
    }

    private static function sign(string $token, int $actorId, int $expires): string {
        if ($token === '' || $actorId < 1 || $expires < 1) return '';
        return $token . '.' . $actorId . '.' . $expires . '.' . self::signature($token, $actorId, $expires);
    }

    private static function signature(string $token, int $actorId, int $expires): string {
        if (!function_exists('wp_salt')) return '';
        $salt = (string) wp_salt('auth');
        if ($salt === '') return '';
        return hash_hmac('sha256', 'support-view|' . $token . '|' . $actorId . '|' . $expires, $salt);
    }

    private static function key(string $token): string {
        return self::TRANSIENT_PREFIX . $token;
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
                (string) ($detail['seq'] ?? ''),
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
            // Audit must never break the support view.
        }
    }
}
