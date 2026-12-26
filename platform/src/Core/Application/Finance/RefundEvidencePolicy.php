<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * One provider refund fact measured against one settled obligation.
 *
 * Provider refund evidence is append-only: a refund that cannot be counted is never dropped,
 * mutated or rewritten. The ingestion authority records the raw fact (provider reference, amount,
 * currency, occurrence instant and fact digest) with a controlled rejection reason, and routes it
 * into the commercial exception vocabulary, so an over-refund is visible to an operator and can
 * never silently reduce the refundable balance past zero.
 *
 * The rule is pure: it takes the settled amount, the already-accepted refund total and the incoming
 * refund amount, and returns whether that amount may be counted. Nothing here reads a database or
 * mutates evidence. An accepted refund adds its amount exactly once; a rejected refund adds nothing,
 * so replaying or duplicating it cannot subtract the same money twice.
 */
final class RefundEvidencePolicy {
    /** Controlled commercial exception reasons for exposure that would exceed the settled amount. */
    public const OVER_REFUND_REASON = 'refund_exceeds_settlement';
    public const OVER_CHARGEBACK_REASON = 'chargeback_exceeds_settlement';
    public const CURRENCY_MISMATCH_REASON = 'currency_mismatch';
    /** Controlled marker on a newly authoritative accepted chargeback (legacy rows lack it). */
    public const CHARGEBACK_ACCEPTED_REASON = 'chargeback_authoritative_lost';
    public static function authoritativeChargebackReason(?string $reason): bool {
        return in_array((string)$reason, array(self::CHARGEBACK_ACCEPTED_REASON, self::OVER_CHARGEBACK_REASON), true);
    }

    /**
     * Assess one incoming refund or chargeback against the settled obligation.
     *
     * Completed refunds and accepted chargebacks both consume the refundable captured amount. A
     * pending, failed, deferred, rejected or reversed fact is excluded because it is not accepted
     * evidence. A currency mismatch is never converted or assumed: the fact is refused and stays
     * visible as evidence for reconciliation. The older three-argument form remains valid for
     * callers that have no chargeback or currency facts.
     *
     * @return array{accepted:bool,reason_code:?string,settled_minor:int,accepted_refunded_minor:int,accepted_chargeback_minor:int,refunded_minor:int,chargeback_minor:int,consumed_minor:int,remaining_minor:int,over_refund_minor:int,over_exposure_minor:int,countable_minor:int}
     */
    public static function assess(int $settledMinor, int $acceptedRefundedMinor, ?int $refundMinor, int $acceptedChargebackMinor = 0, ?string $settledCurrency = null, ?string $factCurrency = null, string $kind = 'refund'): array {
        $settled = max(0, $settledMinor);
        $refunded = max(0, $acceptedRefundedMinor);
        $chargebacks = max(0, $acceptedChargebackMinor);
        $incoming = $refundMinor === null ? 0 : max(0, $refundMinor);
        $consumed = $refunded + $chargebacks;
        $currencyMismatch = $settledCurrency !== null && $factCurrency !== null
            && strtoupper(trim($settledCurrency)) !== strtoupper(trim($factCurrency));
        $projected = $consumed + $incoming;
        $over = max(0, $projected - $settled);
        $accepted = !$currencyMismatch && $over === 0;
        $reason = null;
        if (!$accepted) {
            $reason = $currencyMismatch
                ? self::CURRENCY_MISMATCH_REASON
                : ($kind === 'chargeback' ? self::OVER_CHARGEBACK_REASON : self::OVER_REFUND_REASON);
        }
        $newRefunded = $accepted && $kind === 'refund' ? $refunded + $incoming : $refunded;
        $newChargebacks = $accepted && $kind === 'chargeback' ? $chargebacks + $incoming : $chargebacks;
        $newConsumed = $accepted ? $projected : $consumed;
        return array(
            'accepted' => $accepted,
            'reason_code' => $reason,
            'settled_minor' => $settled,
            'accepted_refunded_minor' => $refunded,
            'accepted_chargeback_minor' => $chargebacks,
            // A rejected fact is excluded, not subtracted: the recorded total stays where it was.
            'refunded_minor' => $newRefunded,
            'chargeback_minor' => $newChargebacks,
            'consumed_minor' => $newConsumed,
            'remaining_minor' => max(0, $settled - $newConsumed),
            'over_refund_minor' => $over,
            'over_exposure_minor' => $over,
            'countable_minor' => $accepted ? $incoming : 0,
        );
    }
}
