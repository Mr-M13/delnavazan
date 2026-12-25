<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService;
use Delnavazan\Platform\Core\Application\PaymentExecution\{PaymentEventIntakeService,PaymentExecutionSupport,PaymentExecutionWorkerContext};

/**
 * Reconcile retained out-of-order refund/chargeback evidence after a settlement, mapping link or
 * existing Finance maintenance pass. Recovery is idempotent and independent of webhook redelivery.
 */
final class DeferredFinancialReconciliationHook {
    public const HOOK = 'dzn_phase_2a2r1_after_settlement_commit';
    public const OBJECT_LINK_HOOK = 'dzn_phase_2a2t_after_provider_object_link';

    public static function register(): void {
        add_action(self::HOOK, array(__CLASS__, 'handle'), 10, 1);
        add_action(self::OBJECT_LINK_HOOK, array(__CLASS__, 'handleObjectLink'), 10, 2);
        add_action(FinanceOutboxIntentDispositionService::HOOK, array(__CLASS__, 'runMaintenance'), 10);
    }

    public static function handleObjectLink(string $canonicalKind, int $canonicalId): void {
        if ($canonicalKind === 'obligation' && $canonicalId > 0) self::handle($canonicalId);
    }

    /** Run reconciliation under the bounded payment worker principal whenever one is configured. */
    private static function runExclusive(callable $work): mixed {
        if (PaymentExecutionWorkerContext::active()) return $work();
        if (PaymentExecutionSupport::workerPrincipalId() >= 1) return (new PaymentExecutionWorkerContext())->run($work);
        return $work();
    }

    public static function handle(int $obligationId): void {
        try {
            self::runExclusive(static function () use ($obligationId): void {
                (new PaymentEventIntakeService())->reconcileDeferredFinancialEvidence((int) $obligationId);
            });
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_financial_reconciliation_failed', (int) $obligationId, 0, get_class($error));
        }
    }

    /** Existing hourly Finance maintenance recovery sweep (runs under the bounded worker principal). */
    public static function runMaintenance(): void {
        try {
            if (!PaymentExecutionWorkerContext::active() && PaymentExecutionSupport::workerPrincipalId() < 1) return;
            self::runExclusive(static function (): void {
                (new PaymentEventIntakeService())->reconcileOutstandingFinancialEvidence();
            });
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_financial_reconciliation_failed', 0, 0, get_class($error));
        }
    }
}
