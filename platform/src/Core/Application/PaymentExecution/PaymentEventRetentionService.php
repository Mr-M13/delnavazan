<?php
namespace Delnavazan\Platform\Core\Application\PaymentExecution;

use Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService;

/**
 * Bounded retention for non-authoritative payment-intake plumbing.
 *
 * The webhook is public, so its receipt/event/decision storage must not grow forever. This sweep deletes
 * only rows that carry no commercial authority:
 *
 *  - a receipt with no provider event (a refused delivery, or a verified delivery that translated
 *    nothing) older than the retention window;
 *  - a provider event older than the window whose decisions are all prunable — `refused` or `ignored`
 *    with no offer, obligation, purchase, commercial evidence, collection intent, renewal cycle or
 *    execution command linked — and whose decision claims are all terminal;
 *  - those events' prunable decisions and terminal claims.
 *
 * It never touches accepted payment evidence, settlements, refund/chargeback review cases, statement
 * events or audit events, and it never deletes a verified receipt that still owns an event. Rows are
 * deleted claims-first, so a settled claim is never left without the decision the schema verifier
 * requires. The bound is the retention window (`dzn_payment_event_retention_days`, default 90) and the
 * per-run batch (`dzn_payment_event_retention_batch`, default 250).
 *
 * The sweep runs from the existing hourly Finance maintenance hook; it adds no scheduled event and no
 * workflow. Each pass is idempotent and bounded, so a failure only leaves the next pass more work.
 */
final class PaymentEventRetentionService {
    public const DEFAULT_RETENTION_DAYS=90;
    public const DEFAULT_BATCH=250;
    public const DAYS_FILTER='dzn_payment_event_retention_days';
    public const BATCH_FILTER='dzn_payment_event_retention_batch';
    /** Only these decision states are plumbing; every other state is retained as authority. */
    public const PRUNABLE_DECISION_STATES=array('refused','ignored');
    /** A decision linked to any of these is authority and is retained regardless of its state. */
    public const PROTECTED_LINK_COLUMNS=array('offer_id','obligation_id','purchase_id','commercial_evidence_id','collection_intent_id','renewal_cycle_id','execution_command_id');
    /** The only tables this sweep may delete from. */
    public const OWNED_TABLES=array('payment_provider_event_receipts','payment_provider_events','payment_provider_event_decisions','payment_provider_event_decision_claims');

    public static function register():void{
        // Ride the existing hourly Finance maintenance pass instead of scheduling a second sweep.
        add_action(FinanceOutboxIntentDispositionService::HOOK,array(__CLASS__,'run'));
    }

    /** A failed sweep never fails the maintenance hook; it only leaves the next pass more work. */
    public static function run():void{
        try{
            (new self())->prune();
        }catch(\Throwable $error){
            if(function_exists('do_action'))do_action('dzn_payment_event_retention_failed',$error->getMessage());
        }
    }

    /**
     * One bounded pass. Returns how many rows of each kind were deleted.
     *
     * @return array{receipts:int,claims:int,decisions:int,events:int}
     */
    public function prune(?string $now=null):array{
        global $wpdb;
        $deleted=array('receipts'=>0,'claims'=>0,'decisions'=>0,'events'=>0);
        if(!isset($wpdb)||!is_object($wpdb))return $deleted;
        $now=$now??PaymentExecutionSupport::now();
        $current=strtotime($now.' UTC');
        if($current===false)throw new \InvalidArgumentException('Payment event retention clock is not readable');
        $cutoff=gmdate('Y-m-d H:i:s',$current-(self::retentionDays()*86400));
        $batch=self::batch();
        $p=$wpdb->prefix.'dzn_';

        $deleted['receipts']=$this->deleteReceipts($p,$cutoff,$batch);
        $eventIds=$this->prunableEventIds($p,$cutoff,$batch);
        if($eventIds!==array()){
            // Claims first: a settled claim must never outlive the decision the schema verifier pairs it
            // with. Then only the decisions that are still prunable, then the event envelope itself.
            // Each statement re-states its own condition, so a decision appended between the scan and
            // the delete is never removed by this pass.
            $deleted['claims']=$this->deleteTerminalClaims($p,$eventIds);
            $deleted['decisions']=$this->deletePrunableDecisions($p,$eventIds);
            $deleted['events']=$this->deleteEvents($p,$eventIds);
        }
        return $deleted;
    }

    public static function retentionDays():int{
        return self::setting(self::DAYS_FILTER,self::DEFAULT_RETENTION_DAYS,1,3650);
    }
    public static function batch():int{
        return self::setting(self::BATCH_FILTER,self::DEFAULT_BATCH,1,1000);
    }

    /** A receipt is plumbing only while no provider event owns it. */
    private function deleteReceipts(string $p,string $cutoff,int $batch):int{
        global $wpdb;
        $table=$p.'payment_provider_event_receipts';
        $ids=$wpdb->get_col($wpdb->prepare(
            "SELECT receipt_row.id FROM {$table} receipt_row WHERE receipt_row.received_at<%s AND NOT EXISTS (SELECT 1 FROM {$p}payment_provider_events event_row WHERE event_row.receipt_id=receipt_row.id) ORDER BY receipt_row.id ASC LIMIT %d",
            $cutoff,$batch
        ));
        $ids=array_map('intval',(array)$ids);
        if($ids===array())return 0;
        $placeholders=implode(',',array_fill(0,count($ids),'%d'));
        $deleted=$wpdb->query($wpdb->prepare(
            "DELETE receipt_row FROM {$table} receipt_row WHERE receipt_row.id IN ({$placeholders}) AND receipt_row.received_at<%s AND NOT EXISTS (SELECT 1 FROM {$p}payment_provider_events event_row WHERE event_row.receipt_id=receipt_row.id)",
            ...array_merge($ids,array($cutoff))
        ));
        return is_int($deleted)?$deleted:0;
    }

    /**
     * Old events that carry no authority: every decision is prunable and no claim is still live.
     *
     * @return list<int>
     */
    private function prunableEventIds(string $p,string $cutoff,int $batch):array{
        global $wpdb;
        $protected=array();
        foreach(self::PROTECTED_LINK_COLUMNS as $column)$protected[]="decision_row.{$column} IS NOT NULL";
        $states=implode(',',array_fill(0,count(self::PRUNABLE_DECISION_STATES),'%s'));
        $sql="SELECT event_row.id FROM {$p}payment_provider_events event_row
            WHERE event_row.received_at<%s
              AND NOT EXISTS (SELECT 1 FROM {$p}payment_provider_event_decisions decision_row
                WHERE decision_row.provider_event_id=event_row.id
                  AND (decision_row.decision_state NOT IN ({$states}) OR ".implode(' OR ',$protected)."))
              AND NOT EXISTS (SELECT 1 FROM {$p}payment_provider_event_decision_claims claim_row
                WHERE claim_row.provider_event_id=event_row.id AND claim_row.claim_state='claimed')
            ORDER BY event_row.id ASC LIMIT %d";
        $args=array_merge(array($cutoff),self::PRUNABLE_DECISION_STATES,array($batch));
        return array_map('intval',(array)$wpdb->get_col($wpdb->prepare($sql,...$args)));
    }

    /** A terminal claim has no live owner; a claim that became live again is left for the next pass. */
    private function deleteTerminalClaims(string $p,array $ids):int{
        global $wpdb;
        if($ids===array())return 0;
        $placeholders=implode(',',array_fill(0,count($ids),'%d'));
        $deleted=$wpdb->query($wpdb->prepare("DELETE FROM {$p}payment_provider_event_decision_claims WHERE provider_event_id IN ({$placeholders}) AND claim_state<>'claimed'",...$ids));
        return is_int($deleted)?$deleted:0;
    }

    /** Only the same prunable, unlinked rows the scan selected are ever deleted. */
    private function deletePrunableDecisions(string $p,array $ids):int{
        global $wpdb;
        if($ids===array())return 0;
        $placeholders=implode(',',array_fill(0,count($ids),'%d'));
        $states=implode(',',array_fill(0,count(self::PRUNABLE_DECISION_STATES),'%s'));
        $protected=array();
        foreach(self::PROTECTED_LINK_COLUMNS as $column)$protected[]="{$column} IS NOT NULL";
        $sql="DELETE FROM {$p}payment_provider_event_decisions WHERE provider_event_id IN ({$placeholders})
              AND decision_state IN ({$states}) AND NOT (".implode(' OR ',$protected).')';
        $deleted=$wpdb->query($wpdb->prepare($sql,...array_merge($ids,self::PRUNABLE_DECISION_STATES)));
        return is_int($deleted)?$deleted:0;
    }

    /** Delete only events that are still prunable at the instant of the statement. */
    private function deleteEvents(string $p,array $ids):int{
        global $wpdb;
        $placeholders=implode(',',array_fill(0,count($ids),'%d'));
        $states=implode(',',array_fill(0,count(self::PRUNABLE_DECISION_STATES),'%s'));
        $protected=array();
        foreach(self::PROTECTED_LINK_COLUMNS as $column)$protected[]="decision_row.{$column} IS NOT NULL";
        $sql="DELETE event_row FROM {$p}payment_provider_events event_row WHERE event_row.id IN ({$placeholders})
              AND NOT EXISTS (SELECT 1 FROM {$p}payment_provider_event_decisions decision_row
                WHERE decision_row.provider_event_id=event_row.id
                  AND (decision_row.decision_state NOT IN ({$states}) OR ".implode(' OR ',$protected)."))
              AND NOT EXISTS (SELECT 1 FROM {$p}payment_provider_event_decision_claims claim_row
                WHERE claim_row.provider_event_id=event_row.id AND claim_row.claim_state='claimed')";
        $deleted=$wpdb->query($wpdb->prepare($sql,...array_merge($ids,self::PRUNABLE_DECISION_STATES)));
        return is_int($deleted)?$deleted:0;
    }

    private static function setting(string $filter,int $default,int $minimum,int $maximum):int{
        $value=$default;
        if(function_exists('apply_filters'))$value=(int)apply_filters($filter,$default);
        return max($minimum,min($maximum,$value));
    }
}
