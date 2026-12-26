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
    private const TARGET_PREFIX = 'dzn_support_target_';
    /** Durable per-token option binding target WordPress session to this Support View. */
    private const DURABLE_TARGET_PREFIX = 'dzn_support_view_durable_target_';
    private const AUDIT_AGGREGATE = 'support_view';
    /** The cookie outlives the view slightly so Exit still restores the operator. */
    private const COOKIE_GRACE = 300;
    /** Strong unique occurrence identity for mandatory write/mode audit rows. */
    private static function occurrenceId(): string {
        try {
            return bin2hex(random_bytes(16));
        } catch (\Throwable $e) {
            return str_replace('.', '', uniqid('', true)) . '-' . (int) getmypid();
        }
    }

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
        self::pruneExpiredDurableMarkers();
        $previous = self::liveContext();
        $previousActorToken = is_array($previous) ? (string) ($previous['actor_session_token'] ?? '') : '';
        if (is_array($previous)) self::end($previous);
        $actorId = (int) get_current_user_id();
        if ($actorId < 1) throw new \InvalidArgumentException('portal_principal_required');
        if (!current_user_can(self::CAPABILITY)) throw new \InvalidArgumentException('support_view_not_permitted');
        $owner = self::ownerUserId();
        if ($owner > 0 && $owner !== $actorId) throw new \InvalidArgumentException('support_view_not_owner');
        // Record trusted server-side evidence of the operator's own session before switching.
        $actorSessionToken = $previousActorToken !== '' ? $previousActorToken : self::currentSessionToken($actorId);
        if ($actorSessionToken === '' || !self::sessionTokenValid($actorId, $actorSessionToken)) {
            throw new \RuntimeException('support_view_unavailable');
        }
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
        $expiresAt = $now + self::TTL_SECONDS;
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
            'expires_at' => $expiresAt,
            'mode' => self::MODE_READ_ONLY,
            'actor_session_token' => $actorSessionToken,
            'target_session_hash' => '',
        );
        // The target session token expires with the signed switch cookie so the
        // browser cannot retain the target authentication past the view lifetime.
        $targetToken = self::createTargetSession($targetUserId, $expiresAt + self::COOKIE_GRACE);
        if ($targetToken === '') throw new \RuntimeException('support_view_unavailable');
        $targetHash = hash('sha256', $targetToken);
        $context['target_session_hash'] = $targetHash;
        $marker = array(
            'reference' => $context['reference'],
            'context_token' => (string) $context['token'],
            'context_token_hash' => hash('sha256', (string) $context['token']),
            'actor_id' => $actorId,
            'kind' => $kind,
            'principal_id' => $principalId,
            'target_user_id' => $targetUserId,
            'target_session_token' => $targetToken,
            'expires_at' => $expiresAt + self::COOKIE_GRACE,
        );
        $contextStored = set_transient(self::key($context['token']), $context, self::TTL_SECONDS + self::COOKIE_GRACE);
        $markerStored = set_transient(self::TARGET_PREFIX . $targetHash, $marker, self::TTL_SECONDS + self::COOKIE_GRACE);
        $durableStored = self::storeDurableTargetMarker($targetHash, $marker);
        if (!$contextStored || !$markerStored || !$durableStored) {
            delete_transient(self::key((string) $context['token']));
            delete_transient(self::TARGET_PREFIX . $targetHash);
            self::forgetDurableTargetMarker($targetHash);
            $manager = self::sessionManager($targetUserId);
            if ($manager !== null) {
                try { $manager->destroy($targetToken); } catch (\Throwable $e) {}
            }
            throw new \RuntimeException('support_view_unavailable');
        }
        self::writeCookie($context);
        self::switchSession($targetUserId, $targetToken);
        self::audit('support_view.started', $context, array());
        return self::publicContext($context);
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
        $context = self::liveContext();
        return $context === null ? null : self::publicContext($context);
    }

    /**
     * The live server-side context including internal operator evidence; never
     * returned to callers outside this service.
     *
     * @return array<string,mixed>|null
     */
    private static function liveContext(): ?array {
        if (!function_exists('get_transient')) return null;
        $cookie = self::readCookie();
        if ($cookie === null || !empty($cookie['expired'])) return null;
        $context = get_transient(self::key($cookie['token']));
        if (!is_array($context)) return null;
        if (!hash_equals((string) ($context['token'] ?? ''), $cookie['token'])) return null;
        if ((int) ($context['actor_id'] ?? 0) !== $cookie['actor']) return null;
        if ((int) ($context['expires_at'] ?? 0) <= time()) return null;
        // The real WordPress session must still be the person being viewed. If it
        // is the operator (or nobody), the view is over: report no context so the
        // request guard restores the operator instead of blocking their admin.
        if (function_exists('get_current_user_id') && (int) get_current_user_id() !== (int) ($context['target_user_id'] ?? 0)) return null;
        if (!self::targetSessionBound($context)) return null;
        return $context;
    }

    /** @param array<string,mixed> $context @return array<string,mixed> */
    private static function publicContext(array $context): array {
        unset($context['actor_session_token']);
        return $context;
    }

    /**
     * Whether the requesting browser holds the exact target session token bound
     * to this server-side context and its matching target marker.
     *
     * @param array<string,mixed> $context
     */
    private static function targetSessionBound(array $context): bool {
        $expectedHash = (string) ($context['target_session_hash'] ?? '');
        if ($expectedHash === '') return false;
        foreach (self::presentedSessionTokens() as $sessionToken) {
            if (!hash_equals($expectedHash, hash('sha256', $sessionToken))) continue;
            $targetId = (int) ($context['target_user_id'] ?? 0);
            if ($targetId < 1 || !self::sessionTokenValid($targetId, $sessionToken)) return false;
            $marker = self::durableTargetMarker(hash('sha256', $sessionToken));
            if ($marker === null && function_exists('get_transient')) {
                $transient = get_transient(self::TARGET_PREFIX . hash('sha256', $sessionToken));
                if (is_array($transient)) $marker = $transient;
            }
            if (!is_array($marker)) return false;
            if (!hash_equals((string) ($marker['context_token_hash'] ?? ''), hash('sha256', (string) ($context['token'] ?? '')))) return false;
            if ((int) ($marker['actor_id'] ?? 0) !== (int) ($context['actor_id'] ?? 0)) return false;
            if ((int) ($marker['target_user_id'] ?? 0) !== (int) ($context['target_user_id'] ?? 0)) return false;
            if ((int) ($marker['expires_at'] ?? 0) <= time()) return false;
            return true;
        }
        return false;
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

    /** Whether this browser's current WordPress session is tracked as a Support View target. */
    public static function hasTargetSessionMarker(): bool {
        return self::markerForCurrentSession() !== null;
    }

    /**
     * Leave the view and restore the operator's own session when server-side
     * operator-session evidence still verifies and the owner gate passes.
     * Otherwise the target session is destroyed and authentication is cleared.
     *
     * @param array<string,mixed>|null $context
     */
    public static function end(?array $context = null): void {
        self::pruneExpiredDurableMarkers();
        if (is_array($context)) {
            $stored = self::storedContextFor($context);
            $context = is_array($stored) ? $stored : null;
        } else {
            $context = self::liveContext();
        }
        if (!is_array($context)) {
            $cookie = self::readCookie();
            $marker = self::markerForCurrentSession();
            if ($cookie !== null || $marker !== null) {
                if (is_array($marker)) self::audit('support_view.expired', self::contextFromMarker($marker), array('restored' => 0));
                elseif ($cookie !== null) self::auditCookieOnlyExpiry($cookie);
                if ($cookie !== null) delete_transient(self::key($cookie['token']));
                if (is_array($marker) && !empty($marker['context_token'])) delete_transient(self::key((string) $marker['context_token']));
                self::destroySupportSession(null, $marker);
                self::clearCookie();
            }
            return;
        }
        $cookie = self::readCookie();
        $cookieMatches = $cookie !== null && empty($cookie['expired'])
            && hash_equals((string) ($context['token'] ?? ''), (string) $cookie['token'])
            && (int) ($context['actor_id'] ?? 0) === (int) $cookie['actor'];
        $marker = self::markerForCurrentSession();
        $willRestore = $cookieMatches && self::targetSessionBound($context) && self::canRestoreActor($context);
        $token = (string) ($context['token'] ?? '');
        if ($token !== '') delete_transient(self::key($token));
        if (is_array($marker) && !empty($marker['context_token'])) delete_transient(self::key((string) $marker['context_token']));
        self::destroySupportSession($context, $marker);
        self::clearCookie();
        $restored = false;
        if ($willRestore) $restored = self::restoreActor($context);
        self::audit('support_view.ended', $context, array('restored' => $restored ? 1 : 0));
    }

    /**
     * Resolve the raw server-side context for a caller-supplied context without
     * trusting caller-held secret fields.
     *
     * @param array<string,mixed> $context
     * @return array<string,mixed>|null
     */
    private static function storedContextFor(array $context): ?array {
        $token = (string) ($context['token'] ?? '');
        if ($token === '' || !function_exists('get_transient')) return null;
        $stored = get_transient(self::key($token));
        if (!is_array($stored)) return null;
        if (!hash_equals((string) ($stored['token'] ?? ''), $token)) return null;
        if (isset($context['actor_id']) && (int) ($stored['actor_id'] ?? 0) !== (int) $context['actor_id']) return null;
        return $stored;
    }

    /**
     * Recover a browser whose switch record expired or is gone.
     *
     * The operator is restored only when the signed cookie is unexpired, the
     * server-side context matches, the owner gate and capability still hold and
     * the operator's original WordPress session token is still valid. In every
     * other case the target session is destroyed and authentication is cleared,
     * requiring explicit reauthentication. Returns true only when the operator
     * was restored.
     */
    public static function recover(): bool {
        self::pruneExpiredDurableMarkers();
        $cookie = self::readCookie();
        $marker = self::markerForCurrentSession();
        if ($cookie === null && $marker === null) return false;
        $context = null;
        if ($cookie !== null) {
            $stored = get_transient(self::key($cookie['token']));
            if (is_array($stored)
                && hash_equals((string) ($stored['token'] ?? ''), $cookie['token'])
                && (int) ($stored['actor_id'] ?? 0) === (int) $cookie['actor']) {
                $context = $stored;
            }
        }
        $willRestore = $cookie !== null && empty($cookie['expired']) && $context !== null
            && self::targetSessionBound($context) && self::canRestoreActor($context);
        if ($context !== null) {
            self::audit('support_view.expired', $context, array('restored' => $willRestore ? 1 : 0));
        } elseif ($marker !== null) {
            self::audit('support_view.expired', self::contextFromMarker($marker), array('restored' => 0));
        } elseif ($cookie !== null) {
            self::auditCookieOnlyExpiry($cookie);
        }
        if ($context !== null) {
            delete_transient(self::key((string) ($context['token'] ?? '')));
        } elseif ($cookie !== null) {
            delete_transient(self::key($cookie['token']));
        }
        if ($marker !== null && !empty($marker['context_token'])) delete_transient(self::key((string) $marker['context_token']));
        self::destroySupportSession($context, $marker);
        self::clearCookie();
        $restored = false;
        if ($willRestore && $context !== null) $restored = self::restoreActor($context);
        return $restored;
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

    /**
     * Record a state-changing request before full access allows it through.
     *
     * Returns false when the audit row could not be persisted; the request guard
     * must refuse the write in that case.
     */
    public static function recordWrite(string $attempt): bool {
        $context = self::context();
        if ($context === null) return false;
        $attempt = substr((string) preg_replace('/[^a-z0-9:_\-\.]/i', '', $attempt), 0, 64);
        if ($attempt === '') return false;
        // A write is an event, not a state: every occurrence gets its own audit row
        // even when the same action is retried.
        return self::audit('support_view.write', $context, array('screen' => $attempt, 'seq' => self::occurrenceId()));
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
    public static function setMode(string $mode, ?array $context = null, ?string &$failure = null): ?array {
        $failure = null;
        $live = self::liveContext();
        if (!is_array($live)) { $failure = 'context_unavailable'; return null; }
        if (is_array($context) && !empty($context['token']) && !hash_equals((string) ($live['token'] ?? ''), (string) $context['token'])) { $failure = 'context_unavailable'; return null; }
        $mode = $mode === self::MODE_FULL ? self::MODE_FULL : self::MODE_READ_ONLY;
        $token = (string) ($live['token'] ?? '');
        if ($token === '') { $failure = 'context_unavailable'; return null; }
        $sequence = self::occurrenceId();
        $event = $mode === self::MODE_FULL ? 'support_view.full_access' : 'support_view.read_only';
        $detail = array('mode_seq' => $sequence, 'requested_mode' => $mode);
        $audited = self::audit($event, $live, $detail);
        if ($mode === self::MODE_FULL && !$audited) {
            // Elevation requires durable audit before the broader mode can be persisted.
            $failure = 'audit_failed';
            return null;
        }
        $live['mode'] = $mode;
        $stored = set_transient(self::key($token), $live, max(1, (int) ($live['expires_at'] ?? 0) - time()) + self::COOKIE_GRACE);
        if ($stored === false) {
            $failure = 'storage_failed';
            if ($mode === self::MODE_READ_ONLY) {
                // A downgrade that cannot be persisted must not leave the live view elevated.
                self::end($live);
            } else {
                // The pre-write audit row records the attempted elevation; mark that the
                // mode was not persisted so the trail does not imply full access became live.
                self::audit('support_view.mode_persist_failed', $live, $detail);
            }
            return null;
        }
        return self::publicContext($live);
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

    /** Create the target's server-side session token with the view-aligned expiry. */
    private static function createTargetSession(int $userId, int $expiresAt): string {
        $manager = self::sessionManager($userId);
        if ($manager === null) return '';
        try {
            return (string) $manager->create($expiresAt);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Make this browser's WordPress session the target person's using the created token. */
    private static function switchSession(int $userId, string $token): void {
        if ($token === '') return;
        if (function_exists('wp_set_current_user')) wp_set_current_user($userId);
        if (!function_exists('wp_set_auth_cookie')) return;
        $ssl = function_exists('is_ssl') ? (bool) is_ssl() : false;
        wp_set_auth_cookie($userId, false, $ssl, $token);
    }

    private static function sessionManager(int $userId): ?object {
        if ($userId < 1 || !class_exists('\WP_Session_Tokens')) return null;
        try {
            return \WP_Session_Tokens::get_instance($userId);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function sessionTokenValid(int $userId, string $token): bool {
        if ($userId < 1 || $token === '') return false;
        $manager = self::sessionManager($userId);
        if ($manager === null) return false;
        try {
            return (bool) $manager->verify($token);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return list<string> Raw session tokens presented by the current request. */
    private static function presentedSessionTokens(): array {
        $tokens = array();
        if (function_exists('wp_get_session_token')) {
            try {
                $primary = wp_get_session_token();
                if (is_string($primary) && $primary !== '') $tokens[] = $primary;
            } catch (\Throwable $e) {}
        }
        if (function_exists('wp_parse_auth_cookie')) {
            foreach (array('LOGGED_IN_COOKIE' => 'logged_in', 'AUTH_COOKIE' => 'auth') as $constant => $scheme) {
                if (!defined($constant)) continue;
                $name = (string) constant($constant);
                if ($name === '' || empty($_COOKIE[$name]) || !is_string($_COOKIE[$name])) continue;
                try {
                    $parsed = wp_parse_auth_cookie((string) $_COOKIE[$name], $scheme);
                } catch (\Throwable $e) {
                    $parsed = null;
                }
                if (is_array($parsed) && !empty($parsed['token']) && is_string($parsed['token'])) $tokens[] = $parsed['token'];
            }
        }
        return array_values(array_unique($tokens));
    }

    private static function currentSessionToken(?int $userId = null): string {
        $tokens = self::presentedSessionTokens();
        if ($userId !== null && $userId > 0) {
            foreach ($tokens as $token) {
                if (self::sessionTokenValid($userId, $token)) return $token;
            }
        }
        return $tokens[0] ?? '';
    }

    /** @return array<string,array<string,mixed>> Markers keyed by presented session-token hash. */
    private static function currentTargetMarkers(): array {
        $markers = array();
        foreach (self::presentedSessionTokens() as $token) {
            $hash = hash('sha256', $token);
            $marker = self::durableTargetMarker($hash);
            if ($marker === null && function_exists('get_transient')) {
                $transient = get_transient(self::TARGET_PREFIX . $hash);
                if (is_array($transient)) $marker = $transient;
            }
            if (is_array($marker) && (int) ($marker['expires_at'] ?? 0) > time()) {
                $targetId = (int) ($marker['target_user_id'] ?? 0);
                if ($targetId < 1 || self::sessionTokenValid($targetId, $token)) $markers[$hash] = $marker;
            }
        }
        return $markers;
    }

    /** @return array<string,mixed>|null */
    private static function markerForCurrentSession(): ?array {
        $markers = self::currentTargetMarkers();
        return $markers === array() ? null : reset($markers);
    }

    /** @return array<string,mixed>|null */
    private static function durableTargetMarker(string $hash): ?array {
        if ($hash === '' || !function_exists('get_option')) return null;
        $record = get_option(self::DURABLE_TARGET_PREFIX . $hash, null);
        if (!is_array($record)) return null;
        if ((int) ($record['expires_at'] ?? 0) <= time()) {
            self::forgetDurableTargetMarker($hash);
            return null;
        }
        return $record;
    }

    /**
     * Bind the target session durably (database option) so a transient eviction does
     * not turn the switched target session into an ordinary user login. The raw target
     * session token stays in WordPress's own session store, never in this durable copy.
     *
     * @param array<string,mixed> $record
     */
    private static function storeDurableTargetMarker(string $hash, array $record): bool {
        if ($hash === '' || !function_exists('update_option') || !function_exists('get_option')) return false;
        unset($record['target_session_token']);
        $name = self::DURABLE_TARGET_PREFIX . $hash;
        update_option($name, $record, false);
        $stored = get_option($name, null);
        if (!is_array($stored)) return false;
        return hash_equals((string) ($stored['context_token_hash'] ?? ''), (string) ($record['context_token_hash'] ?? ''))
            && hash_equals((string) ($stored['reference'] ?? ''), (string) ($record['reference'] ?? ''))
            && (int) ($stored['actor_id'] ?? 0) === (int) ($record['actor_id'] ?? 0)
            && (int) ($stored['target_user_id'] ?? 0) === (int) ($record['target_user_id'] ?? 0)
            && (int) ($stored['expires_at'] ?? 0) === (int) ($record['expires_at'] ?? 0);
    }

    private static function forgetDurableTargetMarker(string $hash): void {
        if ($hash === '' || !function_exists('delete_option')) return;
        delete_option(self::DURABLE_TARGET_PREFIX . $hash);
    }

    /** Bounded sweep for abandoned durable markers whose exact target session has expired. */
    private static function pruneExpiredDurableMarkers(): void {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->options) || !function_exists('delete_option')) return;
        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 25",
                self::DURABLE_TARGET_PREFIX . '%'
            ));
        } catch (\Throwable $e) {
            return;
        }
        foreach ((array) $rows as $row) {
            $name = (string) ($row->option_name ?? '');
            if ($name === '' || !str_starts_with($name, self::DURABLE_TARGET_PREFIX)) continue;
            $rawValue = isset($row->option_value) ? $row->option_value : null;
            if (function_exists('maybe_unserialize')) $value = \maybe_unserialize($rawValue);
            else $value = is_string($rawValue) ? @unserialize($rawValue) : $rawValue;
            $expires = is_array($value) ? (int) ($value['expires_at'] ?? 0) : 0;
            if ($expires > 0 && $expires <= time()) delete_option($name);
        }
    }

    /** Whether the current authenticated WordPress user is a bound Support View target. */
    public static function isCurrentUserBoundTarget(): bool {
        if (!function_exists('get_current_user_id')) return false;
        $current = (int) get_current_user_id();
        if ($current < 1) return false;
        foreach (self::currentTargetMarkers() as $marker) {
            if ((int) ($marker['target_user_id'] ?? 0) === $current) return true;
        }
        return false;
    }

    /** Clear the browser's current auth credential without deleting a deny barrier. */
    public static function clearCurrentAuthentication(): void {
        if (function_exists('wp_destroy_current_session')) wp_destroy_current_session();
        if (function_exists('wp_clear_auth_cookie')) wp_clear_auth_cookie();
        if (function_exists('wp_set_current_user')) wp_set_current_user(0);
    }

    /**
     * @param array<string,mixed> $marker
     * @return array<string,mixed>
     */
    private static function contextFromMarker(array $marker): array {
        return array(
            'reference' => (string) ($marker['reference'] ?? ''),
            'actor_id' => (int) ($marker['actor_id'] ?? 0),
            'kind' => (string) ($marker['kind'] ?? ''),
            'principal_id' => (int) ($marker['principal_id'] ?? 0),
            'target_user_id' => (int) ($marker['target_user_id'] ?? 0),
        );
    }

    /**
     * Restoring the operator requires the owner gate, capability and a still
     * valid server-side session token recorded before the switch.
     *
     * @param array<string,mixed> $context
     */
    private static function canRestoreActor(array $context): bool {
        $actorId = (int) ($context['actor_id'] ?? 0);
        if ($actorId < 1) return false;
        if ((int) ($context['target_user_id'] ?? 0) === $actorId) return false;
        $owner = self::ownerUserId();
        if ($owner < 1 || $owner !== $actorId) return false;
        if (!function_exists('user_can') || !user_can($actorId, self::CAPABILITY)) return false;
        $token = (string) ($context['actor_session_token'] ?? '');
        return self::sessionTokenValid($actorId, $token);
    }

    /**
     * Sign the browser back in as the operator on the verified original session
     * token; never mints a new operator session from cookie data alone.
     *
     * @param array<string,mixed> $context
     */
    private static function restoreActor(array $context): bool {
        if (!self::canRestoreActor($context)) return false;
        $actorId = (int) ($context['actor_id'] ?? 0);
        $token = (string) ($context['actor_session_token'] ?? '');
        if (!function_exists('wp_set_auth_cookie')) return false;
        if (function_exists('wp_set_current_user')) wp_set_current_user($actorId);
        $ssl = function_exists('is_ssl') ? (bool) is_ssl() : false;
        wp_set_auth_cookie($actorId, false, $ssl, $token);
        return true;
    }

    /**
     * Destroy bound target session tokens and matching markers. A durable marker is deleted only
     * after the bound target token is verified revoked/expired; when exact revocation cannot be
     * proven (for example the transient holding the raw token was evicted on another browser), the
     * marker is preserved as a deny barrier until its target token expiry. An unrelated logged-in
     * user is never signed out.
     *
     * @param array<string,mixed>|null $context
     * @param array<string,mixed>|null $marker
     */
    private static function destroySupportSession(?array $context, ?array $marker): bool {
        $tokens = self::presentedSessionTokens();
        $tokenByHash = array();
        foreach ($tokens as $token) $tokenByHash[hash('sha256', $token)] = $token;
        $currentToken = self::currentSessionToken();
        $currentHash = $currentToken !== '' ? hash('sha256', $currentToken) : '';
        $records = self::currentTargetMarkers();
        $contextHash = is_array($context) ? (string) ($context['target_session_hash'] ?? '') : '';
        if ($contextHash !== '') {
            $transient = function_exists('get_transient') ? get_transient(self::TARGET_PREFIX . $contextHash) : null;
            if (is_array($transient)) $records[$contextHash] = $transient;
            elseif (!isset($records[$contextHash])) {
                $durable = self::durableTargetMarker($contextHash);
                if (is_array($durable)) $records[$contextHash] = $durable;
            }
        }
        if (is_array($marker) && $currentHash !== '' && !isset($records[$currentHash])) $records[$currentHash] = $marker;
        $currentIsTarget = false;
        foreach ($records as $hash => $record) {
            $hash = (string) $hash;
            $targetId = (int) ($record['target_user_id'] ?? ($context['target_user_id'] ?? 0));
            $targetToken = (string) ($record['target_session_token'] ?? '');
            if ($targetToken === '' && isset($tokenByHash[$hash])) $targetToken = $tokenByHash[$hash];
            $revoked = false;
            if ($targetId > 0 && $targetToken !== '') {
                $manager = self::sessionManager($targetId);
                if ($manager !== null) {
                    try {
                        $manager->destroy($targetToken);
                        $revoked = !$manager->verify($targetToken);
                    } catch (\Throwable $e) {
                        $revoked = false;
                    }
                }
            }
            $isCurrent = $currentHash !== '' && hash_equals($hash, $currentHash);
            if ($revoked) {
                delete_transient(self::TARGET_PREFIX . $hash);
                self::forgetDurableTargetMarker($hash);
                if ($isCurrent) $currentIsTarget = true;
            } elseif ($isCurrent) {
                // Current browser is the bound target even if the session store could not prove
                // revocation: clear auth and retain the durable marker as a deny barrier.
                $currentIsTarget = true;
            }
            // A noncurrent durable-only marker is intentionally preserved until exact revocation
            // or target-token expiry; it prevents the still-valid target session becoming ordinary.
        }
        if (!$currentIsTarget && $tokenByHash !== array()) {
            foreach ($tokenByHash as $hash => $token) {
                if (!isset($records[$hash])) continue;
                if ((int) ($records[$hash]['target_user_id'] ?? 0) === (int) (function_exists('get_current_user_id') ? get_current_user_id() : 0)) {
                    $currentIsTarget = true;
                }
            }
        }
        // Pre-deploy legacy view: no target_session_hash and no marker. Destroy only the current
        // token when the current identity is exactly the stored target; never touch unrelated users.
        if (!$currentIsTarget && $contextHash === '' && $currentToken !== '' && is_array($context)) {
            $legacyTargetId = (int) ($context['target_user_id'] ?? 0);
            $currentUserId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
            if ($legacyTargetId > 0 && $currentUserId === $legacyTargetId) {
                $manager = self::sessionManager($legacyTargetId);
                if ($manager !== null) {
                    try { $manager->destroy($currentToken); } catch (\Throwable $e) {}
                }
                $currentIsTarget = true;
            }
        }
        if (!$currentIsTarget) return false;
        self::clearCurrentAuthentication();
        return true;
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

    /** @return array{token:string,actor:int,expires:int,expired:bool}|null */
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
        return array('token' => $token, 'actor' => $actor, 'expires' => $expires, 'expired' => $expires <= time());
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
     * Record expiry cleanup when only a stale signed switch cookie survives.
     *
     * @param array<string,mixed> $cookie
     */
    private static function auditCookieOnlyExpiry(array $cookie): void {
        self::audit('support_view.expired', array(
            'reference' => 'cookie:' . substr(hash('sha256', (string) ($cookie['token'] ?? '')), 0, 16),
            'actor_id' => (int) ($cookie['actor'] ?? 0),
            'kind' => '',
            'principal_id' => 0,
            'target_user_id' => 0,
        ), array('restored' => 0, 'cookie_only' => 1));
    }

    /**
     * @param array<string,mixed> $context
     * @param array<string,mixed> $detail
     */
    private static function audit(string $event, array $context, array $detail): bool {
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
                (string) ($detail['mode_seq'] ?? ''),
            )));
            $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE idempotency_key=%s", $key));
            if ($existing !== null) return true;
            $inserted = $wpdb->insert($table, array(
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
            return !empty($inserted);
        } catch (\Throwable $e) {
            // Return false so mandatory pre-write/elevation auditing fails closed; other
            // audit call sites may remain fail-soft where they do not gate a write.
            return false;
        }
    }
}
