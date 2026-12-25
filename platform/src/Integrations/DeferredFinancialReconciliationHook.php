<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentEventIntakeService;

/**
 * Reconcile retained out-of-order refund/chargeback evidence after a settlement commits.
 *
 * The settlement itself is already durable; reconciliation work runs outside its transaction and is
 * idempotent. A failure leaves the retained evidence and its visible exception intact so a later
 * retry (settlement replay, refund redelivery or drain) can complete it without double-counting.
 */
final class DeferredFinancialReconciliationHook {
    public const HOOK = 'dzn_phase_2a2r1_after_settlement_commit';

    public static function register(): void {
        add_action(self::HOOK, array(__CLASS__, 'handle'), 10, 1);
    }

    public static function handle(int $obligationId): void {
        try {
            (new PaymentEventIntakeService())->reconcileDeferredFinancialEvidence((int) $obligationId);
        } catch (\Throwable $error) {
            if (function_exists('do_action')) {
                do_action('dzn_financial_reconciliation_failed', (int) $obligationId, 0, get_class($error));
            }
        }
    }
}
