<?php
namespace Delnavazan\Platform\Admin\Cli;

use Delnavazan\Platform\Core\Application\DirectTermSystemActor;

/**
 * Operator commands for the direct-Term renewal automation.
 *
 * The direct-Term flow is operator-triggered (a "Send payment link" action on the Enrolment Desk).
 * The automation that runs after settlement needs a narrow, self-provisioned system actor. These
 * commands provision and inspect that actor. No command here deletes data or issues an offer.
 */
final class DirectTermCommand {
    public static function register(): void {
        \WP_CLI::add_command('dzn-direct-term', __CLASS__);
    }

    /** Every mutating manual command must run as a real administrator. */
    private static function requireOperator(): int {
        $id = (int) get_current_user_id();
        if (!function_exists('current_user_can') || !current_user_can('manage_options')) {
            \WP_CLI::error('Administrator authorization is required. Run with --user=<administrator_id>.');
        }
        return $id;
    }

    /**
     * Provision the narrow system actor that runs direct-Term activation after payment settlement.
     *
     * The actor holds only read, dzn_manage_commercial_capacity, dzn_bind_commercial_term_funding
     * and dzn_manage_recurring_enrolments — no payment execution, no offer issuance, no post-intro
     * automation.
     *
     * ## EXAMPLES
     *     wp dzn-direct-term provision-actor --user=1
     */
    public function provision_actor(array $args, array $assoc): void {
        self::requireOperator();
        try {
            $id = DirectTermSystemActor::provision();
        } catch (\Throwable $error) {
            if ($error->getMessage() === 'direct_term_automation_unauthorized') {
                \WP_CLI::error('A real administrator is required. Re-run with --user=<administrator_id>.');
            }
            throw $error;
        }
        \WP_CLI::success('Direct-term automation actor ready: ' . $id . '.');
    }

    /** Report the direct-Term automation state without changing anything. */
    public function status(): void {
        self::requireOperator();
        \WP_CLI::log('Actor configured: ' . ((int) get_option(DirectTermSystemActor::USER_OPTION, 0) > 0 ? 'ready' : 'unconfigured'));
        \WP_CLI::log('Activation worker scheduled: ' . (wp_next_scheduled(\Delnavazan\Platform\Integrations\DirectTermActivationWorker::HOOK) ? 'yes' : 'no'));
    }
}
