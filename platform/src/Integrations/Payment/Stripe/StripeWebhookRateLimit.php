<?php
namespace Delnavazan\Platform\Integrations\Payment\Stripe;

/**
 * Bounded admission control for the unauthenticated webhook boundary.
 *
 * Signature verification remains the trust decision; this limiter exists only so an internet scanner
 * cannot turn the public route into unbounded receipt storage. It is a fixed-window counter keyed by
 * provider account and client address, with an account-only fallback when the address is unavailable.
 * Only a keyed digest of the scope is stored — never a client address — and the window map is capped at
 * {@see self::MAX_BUCKETS}, so the limiter itself cannot become the unbounded storage it prevents.
 *
 * A rejected request is answered `429` before the intake is called, so it creates no receipt, event,
 * decision, claim or attempt. Legitimate provider retries are not discarded permanently: the response
 * carries `Retry-After` and the next window admits the retry.
 */
final class StripeWebhookRateLimit {
    /** One option holds the whole bounded window map, so the limiter never writes a row per client. */
    public const OPTION='dzn_payment_webhook_rate_limits';
    /** The per client-address allowance inside one window. */
    public const DEFAULT_LIMIT=60;
    /** The per provider-account ceiling that a rotating address set cannot exceed. */
    public const DEFAULT_ACCOUNT_LIMIT=600;
    /** The fixed window length in seconds. */
    public const DEFAULT_WINDOW_SECONDS=60;
    /** Hard cap on the number of live keys; the map is a bounded option, not an address table. */
    public const MAX_BUCKETS=1024;
    /** The key suffix used when no client address is available. */
    public const ACCOUNT_ONLY='account-only';
    private const LIMIT_FILTER='dzn_payment_webhook_rate_limit';
    private const ACCOUNT_LIMIT_FILTER='dzn_payment_webhook_account_rate_limit';
    private const WINDOW_FILTER='dzn_payment_webhook_rate_window';

    /**
     * The scopes one delivery is judged against: the address scope plus the account ceiling when an
     * address exists, and the account-only scope (at the per-address allowance) when it does not.
     *
     * @return list<array{key:string,limit:int,window:int}>
     */
    public static function scopes(string $providerKey,string $accountSelector,string $clientAddress):array{
        $window=self::windowSeconds();
        $accountKey=self::key($providerKey,$accountSelector,'');
        if(trim($clientAddress)==='')return array(array('key'=>$accountKey,'limit'=>self::limit(),'window'=>$window));
        return array(
            array('key'=>self::key($providerKey,$accountSelector,$clientAddress),'limit'=>self::limit(),'window'=>$window),
            array('key'=>$accountKey,'limit'=>self::accountLimit(),'window'=>$window),
        );
    }

    /** The stored scope digest. The provider account and the address never appear in the option. */
    public static function key(string $providerKey,string $accountSelector,string $clientAddress):string{
        $address=trim($clientAddress);
        return hash('sha256',strtolower(trim($providerKey))."\0".trim($accountSelector)."\0".($address===''?self::ACCOUNT_ONLY:'addr:'.$address));
    }

    /**
     * One fixed-window decision against an in-memory bucket map.
     *
     * The whole map is reduced to the current window on every call, so a stale key can never outlive its
     * window, and the map is truncated to {@see self::MAX_BUCKETS} so a flood of distinct scopes cannot
     * grow the option without bound.
     *
     * @param array<string,array{window:int,count:int}> $buckets
     * @return array{allowed:bool,buckets:array<string,array{window:int,count:int}>,count:int,retry_after:int}
     */
    public static function decide(array $buckets,string $key,int $now,int $limit,int $windowSeconds):array{
        $windowSeconds=max(1,$windowSeconds);
        $limit=max(1,$limit);
        $windowIndex=intdiv(max(0,$now),$windowSeconds);
        $buckets=self::currentWindow($buckets,$windowIndex);
        $bucket=$buckets[$key]??null;
        $count=is_array($bucket)&&(int)($bucket['window']??-1)===$windowIndex?(int)($bucket['count']??0):0;
        if($count>=$limit)return array(
            'allowed'=>false,'buckets'=>$buckets,'count'=>$count,
            'retry_after'=>max(1,(($windowIndex+1)*$windowSeconds)-$now),
        );
        $buckets[$key]=array('window'=>$windowIndex,'count'=>$count+1);
        return array('allowed'=>true,'buckets'=>self::bound($buckets,$key,$windowIndex),'count'=>$count+1,'retry_after'=>0);
    }

    /**
     * Judge one delivery against every scope, updating the map once.
     *
     * @param array<string,array{window:int,count:int}> $buckets
     * @param list<array{key:string,limit:int,window:int}> $scopes
     * @return array{allowed:bool,buckets:array<string,array{window:int,count:int}>,retry_after:int}
     */
    public static function apply(array $buckets,array $scopes,int $now):array{
        $allowed=true;$retryAfter=0;
        foreach($scopes as $scope){
            $result=self::decide($buckets,(string)$scope['key'],$now,(int)$scope['limit'],(int)$scope['window']);
            $buckets=$result['buckets'];
            if(!$result['allowed']){
                $allowed=false;
                $retryAfter=max($retryAfter,(int)$result['retry_after']);
            }
        }
        return array('allowed'=>$allowed,'buckets'=>$buckets,'retry_after'=>$retryAfter);
    }

    /**
     * Persist one bounded decision for this delivery.
     *
     * Storage is fail-open only when WordPress option storage is unavailable (an isolated unit process):
     * the boundary must never take the payment route down because its counter could not be read.
     *
     * @param list<array{key:string,limit:int,window:int}> $scopes
     * @return array{allowed:bool,retry_after:int}
     */
    public static function consume(array $scopes,int $now=0):array{
        $now=$now>0?$now:time();
        if(!function_exists('get_option')||!function_exists('update_option'))return array('allowed'=>true,'retry_after'=>0);
        $buckets=get_option(self::OPTION,array());
        if(!is_array($buckets))$buckets=array();
        $result=self::apply($buckets,$scopes,$now);
        update_option(self::OPTION,$result['buckets'],false);
        return array('allowed'=>(bool)$result['allowed'],'retry_after'=>(int)$result['retry_after']);
    }

    /** Clear the limiter map; used by disposable suites and operator diagnostics, never by delivery. */
    public static function reset():void{
        if(function_exists('delete_option'))delete_option(self::OPTION);
    }

    public static function limit():int{
        return self::setting(self::LIMIT_FILTER,self::DEFAULT_LIMIT,1,600);
    }
    public static function accountLimit():int{
        return self::setting(self::ACCOUNT_LIMIT_FILTER,self::DEFAULT_ACCOUNT_LIMIT,1,6000);
    }
    public static function windowSeconds():int{
        return self::setting(self::WINDOW_FILTER,self::DEFAULT_WINDOW_SECONDS,10,600);
    }

    private static function setting(string $filter,int $default,int $minimum,int $maximum):int{
        $value=$default;
        if(function_exists('apply_filters'))$value=(int)apply_filters($filter,$default);
        return max($minimum,min($maximum,$value));
    }

    /** Reduce the map to the live window: an expired key never contributes to a later allowance. */
    private static function currentWindow(array $buckets,int $windowIndex):array{
        foreach($buckets as $key=>$bucket){
            if(!is_array($bucket)||(int)($bucket['window']??-1)!==$windowIndex)unset($buckets[$key]);
        }
        return $buckets;
    }

    /** Keep the map bounded, retaining the key this delivery is judged by. */
    private static function bound(array $buckets,string $keep,int $windowIndex):array{
        if(count($buckets)<=self::MAX_BUCKETS)return $buckets;
        uasort($buckets,static fn(array $left,array $right):int=>(int)($left['window']??0)<=>(int)($right['window']??0));
        $buckets=array_slice($buckets,-self::MAX_BUCKETS,null,true);
        if(!isset($buckets[$keep])){
            $buckets[$keep]=array('window'=>$windowIndex,'count'=>1);
            $buckets=array_slice($buckets,-self::MAX_BUCKETS,null,true);
        }
        return $buckets;
    }
}
