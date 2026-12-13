<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Infrastructure\Repository\DirectTermActivationRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Enqueue direct-Term activation inside the verified settlement transaction.
 *
 * The job row commits atomically with the payment settlement. Any persistence error is thrown so
 * the payment webhook retries rather than leaving a paid direct-Term offer without an activation
 * path. The job is idempotent by entitlement: a replayed settlement reuses the existing job.
 */
final class DirectTermSettlementHook {
    public static function register(): void {
        add_action('dzn_direct_term_after_entitlement_issued', array(__CLASS__, 'handle'), 10, 3);
    }

    public static function handle(int $entitlementId, int $offerId, int $termId): void {
        if ($entitlementId < 1 || $termId < 1) return;
        $repository = new DirectTermActivationRepository();
        $entitlement = $repository->entitlement($entitlementId);
        if (!$entitlement) throw new \RuntimeException('commercial_entitlement_required');

        $now = gmdate('Y-m-d H:i:s');
        $job = $repository->activeJobForEntitlement($entitlementId, true);
        if ($job === null) {
            try {
                $repository->insertJob(array(
                    'uid' => Identifier::uid(),
                    'purchase_id' => (int) $entitlement->purchase_id,
                    'term_id' => $termId,
                    'offer_id' => $offerId,
                    'entitlement_id' => $entitlementId,
                    'state' => 'queued',
                    'attempt_count' => 0,
                    'next_attempt_at' => $now,
                    'lease_token_digest' => null,
                    'lease_expires_at' => null,
                    'last_error_code' => null,
                    'last_error_detail' => null,
                    'completed_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ));
            } catch (\Throwable $error) {
                $job = $repository->activeJobForEntitlement($entitlementId, true);
                if (!$job) throw $error;
            }
        }
    }
}
