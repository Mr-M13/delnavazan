<?php
namespace Delnavazan\Platform\Core\Application\Finance\Integrity;

use Delnavazan\Platform\Core\Application\Finance\{FinanceRule,FinanceSupport};

/**
 * Pure FIN-014 statement balance and immutable version derivation.
 *
 * The statement's appended events are the one settlement ledger. Balances are exact integers in the
 * statement's own single currency: no conversion, no implicit credit application, no external payment.
 * A malformed event set fails closed instead of producing a misleading outstanding or credit figure.
 */
final class FinanceStatementLedger {
    /**
     * @param iterable<object> $events finance_statement_events rows in event sequence order
     * @return array{payable_amount_minor:int,adjustments_net_minor:int,net_paid_minor:int,effective_payable_minor:int,outstanding_minor:int,credit_minor:int,payment_count:int,reversal_count:int,adjustment_count:int}
     */
    public static function balances(object $statement,iterable $events):array{
        $payable=(int)$statement->payable_amount_minor;
        $currency=(string)$statement->currency;
        $adjustments=0;$netPaid=0;$payments=array();$reversed=array();$paymentCount=0;$reversalCount=0;$adjustmentCount=0;
        foreach($events as $event){
            $type=(string)($event->event_type??'');
            if($type==='payment_recorded'){
                $amount=self::eventAmount($event,$payable);
                self::assertCurrency($event,$currency);
                if($amount<1)throw new \RuntimeException('statement_totals_mismatch');
                $netPaid+=$amount;$paymentCount++;
                $payments[(int)$event->id]=$amount;
            }elseif($type==='payment_reversed'){
                $paymentEventId=(int)($event->reverses_event_id??0);
                $amount=isset($payments[$paymentEventId])?$payments[$paymentEventId]:self::eventAmount($event,$payable);
                self::assertCurrency($event,$currency);
                if($amount<1)throw new \RuntimeException('statement_totals_mismatch');
                $netPaid-=$amount;$reversalCount++;
                if($paymentEventId>0)$reversed[$paymentEventId]=true;
            }elseif($type==='adjustment_recorded'){
                $kind=(string)($event->adjustment_type??'');
                if(!in_array($kind,FinanceRule::STATEMENT_ADJUSTMENT_TYPES,true))throw new \RuntimeException('statement_derivation_mismatch');
                self::assertCurrency($event,$currency);
                $amount=self::eventAmount($event,0);
                if($amount<1)throw new \RuntimeException('statement_totals_mismatch');
                $adjustments+=$kind==='debit'?$amount:-$amount;$adjustmentCount++;
            }
        }
        $effective=max(0,$payable+$adjustments);
        $outstanding=max(0,$effective-$netPaid);
        $credit=max(0,$netPaid-$effective);
        return array(
            'payable_amount_minor'=>$payable,
            'adjustments_net_minor'=>$adjustments,
            'net_paid_minor'=>$netPaid,
            'effective_payable_minor'=>$effective,
            'outstanding_minor'=>$outstanding,
            'credit_minor'=>$credit,
            'payment_count'=>$paymentCount,
            'reversal_count'=>$reversalCount,
            'adjustment_count'=>$adjustmentCount,
        );
    }

    /**
     * Prove every balance-affecting event against the statement currency and lineage, then return balances.
     *
     * @param iterable<object> $events
     * @return array<string,int>
     */
    public static function assertEvents(object $statement,iterable $events):array{
        $events=is_array($events)?$events:iterator_to_array($events,false);
        $currency=(string)$statement->currency;
        $payments=array();$reversed=array();$lastReversalAt=array();
        foreach($events as $event){
            $type=(string)($event->event_type??'');
            if(!FinanceRule::member($type,FinanceRule::STATEMENT_EVENT_TYPES))throw new \RuntimeException('statement_derivation_mismatch');
            if($type==='payment_recorded'){
                $amount=self::eventAmount($event,(int)$statement->payable_amount_minor);
                self::assertCurrency($event,$currency);
                if($amount<1)throw new \RuntimeException('statement_totals_mismatch');
                $payments[(int)$event->id]=$amount;
            }elseif($type==='payment_reversed'){
                $paymentEventId=(int)($event->reverses_event_id??0);
                if($paymentEventId<1||!isset($payments[$paymentEventId])||isset($reversed[$paymentEventId]))throw new \RuntimeException('statement_derivation_mismatch');
                $amount=self::eventAmount($event,(int)$statement->payable_amount_minor);
                self::assertCurrency($event,$currency);
                if($amount!==$payments[$paymentEventId])throw new \RuntimeException('statement_totals_mismatch');
                $reversed[$paymentEventId]=true;
            }elseif($type==='adjustment_recorded'){
                $kind=(string)($event->adjustment_type??'');
                if(!in_array($kind,FinanceRule::STATEMENT_ADJUSTMENT_TYPES,true))throw new \RuntimeException('statement_derivation_mismatch');
                self::assertCurrency($event,$currency);
                $amount=self::eventAmount($event,0);
                if($amount<1)throw new \RuntimeException('statement_totals_mismatch');
                $date=(string)($event->adjustment_effective_date??'');
                if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||strtotime($date.' UTC')===false)throw new \RuntimeException('statement_derivation_mismatch');
            }
        }
        $state=(string)($statement->state??'');
        $balances=self::balances($statement,$events);
        if(in_array($state,array('draft','withdrawn','superseded'),true)&&$balances['payment_count']+$balances['adjustment_count']+$balances['reversal_count']>0)throw new \RuntimeException('statement_derivation_mismatch');
        if($state==='paid'&&$balances['outstanding_minor']!==0)throw new \RuntimeException('statement_totals_mismatch');
        if($balances['adjustments_net_minor']+$balances['payable_amount_minor']<0)throw new \RuntimeException('statement_totals_mismatch');
        return $balances;
    }

    /** @param array<string,mixed> $values */
    public static function versionDigest(array $values):string{
        $ordered=array();
        $ints=array('statement_id','version_number','payable_amount_minor','adjustments_net_minor','net_paid_minor','effective_payable_minor','outstanding_minor','credit_minor','line_count','source_version_id','event_id');
        foreach(FinanceRule::STATEMENT_VERSION_DIGEST_FIELDS as $field){
            $value=$values[$field]??null;
            if($value!==null&&in_array($field,$ints,true))$value=(int)$value;
            $ordered[$field]=$value;
        }
        return FinanceSupport::digest(FinanceRule::STATEMENT_VERSION_DIGEST_FIELDS,$ordered);
    }

    /** @param array<string,mixed> $version */
    public static function versionDigestMatches(array $version):bool{
        $expected=self::versionDigest($version);
        return hash_equals((string)($version['version_digest']??''),$expected);
    }

    private static function eventAmount(object $event,int $legacyFallback):int{
        if(property_exists($event,'amount_minor')&&$event->amount_minor!==null)return (int)$event->amount_minor;
        return max(0,$legacyFallback);
    }

    private static function assertCurrency(object $event,string $statementCurrency):void{
        if(!property_exists($event,'currency')||$event->currency===null||(string)$event->currency==='')return;
        if((string)$event->currency!==$statementCurrency)throw new \RuntimeException('currency_mismatch_for_statement');
    }
}
