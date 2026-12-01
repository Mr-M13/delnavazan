<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/**
 * Shared-seam adapter for the terminal disposition of notification intents that no delivery
 * authority can route.
 *
 * The Finance intents are identity-only rows in the shared `platform_outbox`. Their owning phase
 * inserts them and never updates them again, so the delivery authority must close them explicitly
 * rather than leave them pending forever. A closure is a compare-and-swap on `status='pending'`:
 * the row is preserved, the reason is recorded in `failure_reason_code`, and a concurrent claim
 * that moved the row first makes the update affect zero rows instead of overwriting it.
 */
final class PlatformOutboxDispositionRepository {
    private string $p;
    public function __construct(){global $wpdb;$this->p=$wpdb->prefix.'dzn_';}

    /** Pending rows of the named intent vocabulary, oldest first. */
    public function pendingIntents(array $eventTypes,int $limit=50):array{
        global $wpdb;
        $limit=max(1,min(200,$limit));
        if($eventTypes===array())return array();
        $placeholders=implode(',',array_fill(0,count($eventTypes),'%s'));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id,aggregate_type,aggregate_id,event_type,available_at FROM {$this->p}platform_outbox
             WHERE status='pending' AND notification_id IS NULL AND invitation_id IS NULL AND generation_id IS NULL
               AND event_type IN ({$placeholders}) ORDER BY id ASC LIMIT %d",
            ...array_merge($eventTypes,array($limit))
        ))?:array();
    }

    /**
     * Close one pending row as a terminal, explicitly not-applicable intent.
     *
     * The row is never deleted and no financial aggregate is touched. `1` is the closure; `0` means
     * another writer already moved the row out of `pending`.
     */
    public function settleNotApplicable(int $id,string $status,string $reason,string $now):int{
        global $wpdb;
        $changed=$wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}platform_outbox SET status=%s,failure_reason_code=%s,processed_at=%s
             WHERE id=%d AND status='pending'",
            $status,$reason,$now,$id
        ));
        if($changed===false)throw new \RuntimeException('finance_intent_disposition_failed: '.$wpdb->last_error);
        return (int)$changed;
    }
}
