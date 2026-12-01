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
    /** Controlled commercial exception reason for a refund that would exceed the settled amount. */
    public const OVER_REFUND_REASON = 'refund_exceeds_settlement';

    /**
     * @return array{accepted:bool,reason_code:?string,settled_minor:int,accepted_refunded_minor:int,refunded_minor:int,remaining_minor:int,over_refund_minor:int,countable_minor:int}
     */
    public static function assess(int $settledMinor, int $acceptedRefundedMinor, ?int $refundMinor): array {
        $settled = max(0, $settledMinor);
        $refunded = max(0, $acceptedRefundedMinor);
        $incoming = $refundMinor === null ? 0 : max(0, $refundMinor);
        $projected = $refunded + $incoming;
        $over = max(0, $projected - $settled);
        $accepted = $over === 0;
        return array(
            'accepted' => $accepted,
            'reason_code' => $accepted ? null : self::OVER_REFUND_REASON,
            'settled_minor' => $settled,
            'accepted_refunded_minor' => $refunded,
            // A rejected fact is excluded, not subtracted: the recorded total stays where it was.
            'refunded_minor' => $accepted ? $projected : $refunded,
            'remaining_minor' => $accepted ? max(0, $settled - $projected) : max(0, $settled - $refunded),
            'over_refund_minor' => $over,
            'countable_minor' => $accepted ? $incoming : 0,
        );
    }
}
