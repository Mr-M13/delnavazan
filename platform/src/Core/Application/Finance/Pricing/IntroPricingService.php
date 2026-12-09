<?php
namespace Delnavazan\Platform\Core\Application\Finance\Pricing;

/**
 * Resolves the authoritative free/paid introductory price for one booking request.
 *
 * Two facts decide the price and both are read at the quote instant:
 *
 * - the country comes from the **latest** contact snapshot of the request, which is the same
 *   snapshot every other read surface presents. A corrected country therefore cannot be charged
 *   the superseded region's price.
 * - the amount comes from the regional price row in force at that instant, so a future-dated price
 *   is never charged early and a backdated change cannot retroactively re-price an issued quote.
 *
 * The returned `price_id`, `price_effective_from` and `contact_snapshot_id` are the selected
 * source; the paid-intro obligation records them so an accepted obligation keeps the version it
 * was priced from.
 */
final class IntroPricingService {
    public function __construct(private ?RegionalPricingService $regional = null) {
        $this->regional ??= new RegionalPricingService();
    }

    /**
     * @return array{configured:bool,mode:string,amount_minor:int,currency:?string,region_code:?string,price_id:int,price_effective_from:?string,contact_snapshot_id:int,priced_at:string}
     */
    public function forBooking(int $bookingRequestId, ?string $asOf = null): array {
        if ($bookingRequestId < 1) throw new \InvalidArgumentException('intro_booking_required');
        $instant = RegionalPricingRule::instant($asOf);
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        // The latest snapshot wins, exactly like the coordination and journey reads that display
        // the request. Snapshot 1 is history once a corrected contact has been recorded.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT request.id,contact.country,contact.id contact_snapshot_id FROM {$p}booking_requests request
             INNER JOIN {$p}booking_request_contact_snapshots contact ON contact.id=(
                 SELECT latest.id FROM {$p}booking_request_contact_snapshots latest
                 WHERE latest.booking_request_id=request.id
                 ORDER BY latest.snapshot_sequence DESC,latest.id DESC LIMIT 1
             )
             WHERE request.id=%d AND request.privacy_erased_at IS NULL",
            $bookingRequestId
        ));
        if (!$row) throw new \InvalidArgumentException('intro_booking_required');
        $snapshotId = (int) ($row->contact_snapshot_id ?? 0);
        $country = strtoupper(trim((string) ($row->country ?? '')));
        // Countries outside the supported regional map settle in the USD default. This keeps
        // Teacher acceptance available for every valid booking request and matches the public
        // price ledger, which presents the same default currency.
        $region = RegionalPricingRule::regionForCountry($country);
        $authority = $this->regional->activeForRegion($region, $instant);
        // A region can exist before its administrator price does (a newly supported currency).
        // Falling back to the USD default keeps that booking priced instead of silently free.
        $pricedRegion = $region;
        if (!$authority && $region !== RegionalPricingRule::DEFAULT_REGION) {
            $fallback = $this->regional->activeForRegion(RegionalPricingRule::DEFAULT_REGION, $instant);
            if ($fallback !== null) {
                $pricedRegion = RegionalPricingRule::DEFAULT_REGION;
                $authority = $fallback;
            }
        }
        if (!$authority) return $this->free($pricedRegion, $snapshotId, $instant);
        $mode = (string) $authority['introductory_mode'];
        $amount = RegionalPricingRule::introductoryAmountMinor($mode, $authority['introductory_amount_minor'] === null ? null : (int) $authority['introductory_amount_minor']);
        if ($mode === RegionalPricingRule::INTRO_PAID && $amount < 1) throw new \RuntimeException('intro_price_not_configured');
        return array(
            'configured' => true, 'mode' => $mode, 'amount_minor' => $amount,
            'currency' => (string) $authority['currency'], 'region_code' => $pricedRegion,
            'price_id' => (int) ($authority['price_id'] ?? 0),
            'price_effective_from' => ($authority['effective_from'] ?? null) === null ? null : (string) $authority['effective_from'],
            'contact_snapshot_id' => $snapshotId,
            'priced_at' => $instant,
        );
    }

    /** @return array{configured:bool,mode:string,amount_minor:int,currency:?string,region_code:?string,price_id:int,price_effective_from:?string,contact_snapshot_id:int,priced_at:string} */
    private function free(?string $regionCode, int $contactSnapshotId, string $instant): array {
        return array(
            'configured' => false, 'mode' => RegionalPricingRule::INTRO_FREE, 'amount_minor' => 0,
            'currency' => null, 'region_code' => $regionCode, 'price_id' => 0,
            'price_effective_from' => null, 'contact_snapshot_id' => $contactSnapshotId,
            'priced_at' => $instant,
        );
    }
}
