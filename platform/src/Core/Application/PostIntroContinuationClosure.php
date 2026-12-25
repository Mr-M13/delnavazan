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
        if ((string) ($offer->source_kind ?? '') !== 'continuation_case') return false;
        $caseId = (int) ($offer->continuation_case_id ?? 0);
        if ($caseId < 1) return true;
        $continuations ??= new CanonicalContinuationRepository();
        return self::isClosed($continuations->caseById($caseId));
    }
}
