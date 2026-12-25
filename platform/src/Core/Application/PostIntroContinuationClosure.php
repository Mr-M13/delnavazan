<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalContinuationRepository;

/**
 * Single authoritative predicate for whether a post-introduction continuation is closed for money
 * and activation.
 *
 * `reservation.state='released'` is deliberately NOT a closure signal: the normal Q → R1 handoff
 * releases the predecessor hold once the successor protected-capacity claim is durable, while the
 * continuation remains active for later instalments and idempotent activation retries. Closure is
 * the terminal continuation decision (cancellation/no-show/decline/other teacher or contact), or a
 * missing continuation case.
 */
final class PostIntroContinuationClosure {
    public static function isClosed(?object $case): bool {
        return !$case || (string) ($case->current_decision ?? '') !== CanonicalContinuationRule::DECISION_CONTINUE;
    }

    public static function forOffer(object $offer, ?CanonicalContinuationRepository $continuations = null): bool {
        $sourceKind = (string) ($offer->source_kind ?? '');
        $caseId = (int) ($offer->continuation_case_id ?? 0);
        if ($sourceKind === 'direct_term') return false;
        if ($sourceKind === 'continuation_case' && $caseId < 1) return true;
        // Legacy rows with no source_kind but a continuation_case_id are still continuation money.
        if ($caseId < 1) return false;
        $continuations ??= new CanonicalContinuationRepository();
        return self::isClosed($continuations->caseById($caseId));
    }
}
