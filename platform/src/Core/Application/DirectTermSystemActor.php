<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Dedicated least-privilege principal for direct-Term renewal automation.
 *
 * The actor exists only to re-enter the existing commercial and recurring authorities for a Term
 * that an administrator already created directly (no intro, no booking chain). It is not an
 * administrator, cannot log in through the normal UI, and holds exactly the capabilities those
 * three authorities require: capacity claim, term funding bind, and recurring-enrolment establish.
 *
 * Ordinary runtime execution is deliberately read-only with respect to identity: {@see run()}
 * adopts an already provisioned actor or fails closed. Creating or repairing the role/user is an
 * explicit administrator operation through {@see provision()}, never an implicit side effect of a
 * payment webhook or a background worker.
 */
final class DirectTermSystemActor {
    public const USER_OPTION = 'dzn_direct_term_automation_user_id';
    public const USER_MARKER = 'dzn_direct_term_automation_actor';
    public const ROLE = 'dzn_direct_term_automation';
    public const LOGIN = 'dzn_direct_term_automation';
    /** The exact role capability set. Nothing outside this list may remain on the role. */
    public const CAPABILITIES = array(
        'read',
        'dzn_manage_commercial_capacity',
        'dzn_bind_commercial_term_funding',
        'dzn_manage_recurring_enrolments',
    );
    /**
     * `$user->caps` also stores the role slug; `$user->allcaps` contains only capabilities.
     * The role slug is accepted solely in `caps`, never as an effective capability.
     */
    public const ALLOWED_CAPABILITIES = array(
        'read',
        'dzn_manage_commercial_capacity',
        'dzn_bind_commercial_term_funding',
        'dzn_manage_recurring_enrolments',
        'dzn_direct_term_automation',
    );
    /** Capabilities that must never reach the automation identity. */
    public const FORBIDDEN_CAPABILITIES = array(
        'manage_options',
        'dzn_manage_post_intro_automation',
        'dzn_manage_canonical_lesson_delivery',
        'dzn_override_canonical_lesson_schedule_availability',
        'dzn_manage_payment_execution',
        'dzn_manage_payment_providers',
    );

    /**
     * Run one unit of work under the already provisioned principal.
     *
     * Nothing here creates a role, inserts a user, adds/removes a capability or writes the actor
     * option. A missing, widened, multi-role or directly granted identity is rejected before any
     * work executes.
     */
    public static function run(callable $work): mixed {
        $userId = self::ensure();
        $previous = get_current_user_id();
        wp_set_current_user($userId);
        try {
            if ((int) get_current_user_id() !== $userId) {
                throw new \RuntimeException('direct_term_automation_identity_not_effective');
            }
            foreach (self::CAPABILITIES as $capability) {
                if (!current_user_can($capability)) {
                    throw new \RuntimeException('direct_term_automation_identity_not_effective');
                }
            }
            return $work($userId);
        } finally {
            wp_set_current_user($previous > 0 ? $previous : 0);
        }
    }

    /** Whether a valid, narrowly scoped direct-Term automation principal is configured. */
    public static function isConfigured(): bool {
        try {
            self::ensure();
            return true;
        } catch (\Throwable $error) {
            return false;
        }
    }

    /** Resolve and validate the configured principal (read-only, fail-closed). */
    public static function ensure(): int {
        $userId = (int) get_option(self::USER_OPTION, 0);
        if ($userId < 1) {
            throw new \RuntimeException('direct_term_automation_unconfigured');
        }
        return self::validate($userId);
    }

    /** Provision or repair the dedicated identity (administrator or genuine WP-CLI bootstrap only). */
    public static function provision(): int {
        if (self::isRealCliBootstrapContext()) {
            self::requireCliBootstrapPrincipal();
            return self::applyProvision();
        }
        self::requireAuthenticatedAdministrator();
        return self::applyProvision();
    }

    /** Alias for the controlled bootstrap entry point. */
    public static function bootstrap(): int {
        return self::provision();
    }

    private static function applyProvision(): int {
        // Ownership preflight BEFORE any role, user or option write. The configured option alone is
        // not proof of ownership: an existing reserved-login account must already carry the trusted
        // plugin marker, and a configured non-reserved account must be a marked principal too.
        $configuredUserId = (int) get_option(self::USER_OPTION, 0);
        $existingUser = get_user_by('login', self::LOGIN);
        if ($existingUser instanceof \WP_User && get_user_meta((int) $existingUser->ID, self::USER_MARKER, true) !== '1') {
            throw new \RuntimeException('direct_term_automation_actor_conflict');
        }
        if ($configuredUserId > 0) {
            $configuredUser = get_user_by('id', $configuredUserId);
            if ($configuredUser instanceof \WP_User
                && get_user_meta($configuredUserId, self::USER_MARKER, true) !== '1'
                && (!$existingUser instanceof \WP_User || (int) $existingUser->ID !== $configuredUserId)) {
                throw new \RuntimeException('direct_term_automation_actor_conflict');
            }
        }
        $role = get_role(self::ROLE);
        if (!$role) {
            $role = add_role(self::ROLE, 'Delnavazan Direct-Term Automation', array_fill_keys(self::CAPABILITIES, true));
            if (!$role) throw new \RuntimeException('direct_term_automation_role_unavailable');
        }
        foreach (self::roleCapabilitySet($role) as $capability) {
            if (!in_array($capability, self::CAPABILITIES, true)) $role->remove_cap($capability);
        }
        foreach (self::CAPABILITIES as $capability) {
            if (!$role->has_cap($capability)) $role->add_cap($capability);
        }
        self::assertRoleCapabilities($role);

        $user = $existingUser;
        if ($user instanceof \WP_User) {
            $userId = (int) $user->ID;
            $user->set_role(self::ROLE);
            foreach ((array) ($user->caps ?? array()) as $capability => $granted) {
                if ($granted && (string) $capability !== self::ROLE) $user->remove_cap((string) $capability);
            }
            update_user_meta($userId, self::USER_MARKER, '1');
        } else {
            $id = wp_insert_user(array(
                'user_login' => self::LOGIN,
                'user_pass' => wp_generate_password(64, true, true),
                'user_email' => self::LOGIN . '@example.invalid',
                'display_name' => 'Delnavazan Direct-Term Automation',
                'role' => self::ROLE,
            ));
            if (is_wp_error($id) || (int) $id < 1) throw new \RuntimeException('direct_term_automation_user_unavailable');
            $userId = (int) $id;
            update_user_meta($userId, self::USER_MARKER, '1');
        }
        update_option(self::USER_OPTION, $userId, false);
        return self::validate($userId);
    }

    /** Reject any identity that is not exactly one dedicated role with no direct grants. */
    private static function validate(int $userId): int {
        $user = get_user_by('id', $userId);
        if (!$user instanceof \WP_User) {
            throw new \RuntimeException('direct_term_automation_actor_invalid');
        }
        if (isset($user->user_status) && (int) $user->user_status !== 0) {
            throw new \RuntimeException('direct_term_automation_actor_invalid');
        }
        if (get_user_meta($userId, self::USER_MARKER, true) !== '1') {
            throw new \RuntimeException('direct_term_automation_actor_unverified');
        }

        $roles = array_values(array_unique(array_map('strval', (array) ($user->roles ?? array()))));
        if ($roles !== array(self::ROLE)) {
            throw new \RuntimeException('direct_term_automation_actor_role_invalid');
        }

        foreach ((array) ($user->caps ?? array()) as $capability => $granted) {
            if ($granted && (string) $capability !== self::ROLE) {
                throw new \RuntimeException('direct_term_automation_actor_direct_grant');
            }
        }

        $role = get_role(self::ROLE);
        if (!$role) throw new \RuntimeException('direct_term_automation_role_missing');
        self::assertRoleCapabilities($role);

        $userCapabilities = self::effectiveCapabilities((array) ($user->allcaps ?? array()));
        foreach (self::CAPABILITIES as $capability) {
            if (!in_array($capability, $userCapabilities, true)) {
                throw new \RuntimeException('direct_term_automation_capability_missing');
            }
        }
        foreach ($userCapabilities as $capability) {
            if (in_array($capability, self::FORBIDDEN_CAPABILITIES, true)) {
                throw new \RuntimeException('direct_term_automation_capability_forbidden');
            }
            if (!in_array($capability, self::ALLOWED_CAPABILITIES, true)) {
                throw new \RuntimeException('direct_term_automation_capability_unexpected');
            }
        }
        return $userId;
    }

    private static function isRealCliBootstrapContext(): bool {
        return PHP_SAPI === 'cli'
            && defined('WP_CLI')
            && WP_CLI === true
            && class_exists('WP_CLI', false)
            && method_exists('WP_CLI', 'get_runner');
    }

    private static function requireCliBootstrapPrincipal(): void {
        $principalId = (int) get_current_user_id();
        if ($principalId < 1) return;
        $principal = get_user_by('id', $principalId);
        if (!$principal instanceof \WP_User
            || (isset($principal->user_status) && (int) $principal->user_status !== 0)
            || !current_user_can('manage_options')
            || !user_can($principal, 'manage_options')) {
            throw new \RuntimeException('direct_term_automation_administrator_required');
        }
    }

    private static function requireAuthenticatedAdministrator(): void {
        $administratorId = (int) get_current_user_id();
        if ($administratorId < 1) {
            throw new \RuntimeException('direct_term_automation_administrator_required');
        }
        $administrator = get_user_by('id', $administratorId);
        if (!$administrator instanceof \WP_User) {
            throw new \RuntimeException('direct_term_automation_administrator_required');
        }
        if (isset($administrator->user_status) && (int) $administrator->user_status !== 0) {
            throw new \RuntimeException('direct_term_automation_administrator_required');
        }
        if (!current_user_can('manage_options') || !user_can($administrator, 'manage_options')) {
            throw new \RuntimeException('direct_term_automation_administrator_required');
        }
    }

    private static function assertRoleCapabilities(object $role): void {
        $granted = self::roleCapabilitySet($role);
        foreach (self::CAPABILITIES as $capability) {
            if (!in_array($capability, $granted, true)) {
                throw new \RuntimeException('direct_term_automation_capability_missing');
            }
        }
        foreach ($granted as $capability) {
            if (in_array($capability, self::FORBIDDEN_CAPABILITIES, true)) {
                throw new \RuntimeException('direct_term_automation_capability_forbidden');
            }
            if (!in_array($capability, self::CAPABILITIES, true)) {
                throw new \RuntimeException('direct_term_automation_role_capability_invalid');
            }
        }
    }

    /** @return list<string> */
    private static function roleCapabilitySet(object $role): array {
        $capabilities = array();
        if (isset($role->capabilities) && is_array($role->capabilities)) {
            foreach ($role->capabilities as $capability => $granted) {
                if ($granted) $capabilities[] = (string) $capability;
            }
        } else {
            foreach (self::ALLOWED_CAPABILITIES as $capability) {
                if ($role->has_cap($capability)) $capabilities[] = $capability;
            }
        }
        $capabilities = array_values(array_unique($capabilities));
        sort($capabilities);
        return $capabilities;
    }

    /** @return list<string> */
    private static function effectiveCapabilities(array $capabilities): array {
        $granted = array();
        foreach ($capabilities as $capability => $value) {
            if ($value && (string) $capability !== self::ROLE) $granted[] = (string) $capability;
        }
        $granted = array_values(array_unique($granted));
        sort($granted);
        return $granted;
    }
}
