<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * Phase 2A.2-U digest boundary (U-D18).
 *
 * Every Finance command is arbitrated by a keyed `command_key_digest` plus a `command_payload_digest`;
 * every derivation carries a keyed digest over the exact canonical inputs it named; every audit and
 * outbox row is keyed by a derived digest so an identical replay converges on one durable row instead
 * of duplicating evidence. No raw key, request body, evidence reference or provider reference is ever
 * persisted — only the digest.
 */
final class FinanceIdempotency {
    private const DOMAIN='finance_v1';
    private static bool $provisionedSaltOnly=false;
    private static ?string $provisionedSalt=null;

    /**
     * Run a read-only Finance report with an already-provisioned key only. If the custom Finance
     * salt cannot be resolved from existing SECRET_KEY/secret_key material, refuse before deriving
     * any digest instead of letting WordPress initialize and persist fallback key material.
     */
    public static function withProvisionedSaltOnly(callable $callback): mixed{
        $previousFlag=self::$provisionedSaltOnly;
        $previousSalt=self::$provisionedSalt;
        self::$provisionedSaltOnly=true;
        self::$provisionedSalt=null;
        try{return $callback();}
        finally{self::$provisionedSaltOnly=$previousFlag;self::$provisionedSalt=$previousSalt;}
    }

    private static function salt(): string{
        if(!self::$provisionedSaltOnly)return wp_salt(self::DOMAIN);
        if(self::$provisionedSalt!==null)return self::$provisionedSalt;
        $ready=false;
        if(defined('SECRET_KEY')&&SECRET_KEY){
            $duplicated=array();
            foreach(array('AUTH','SECURE_AUTH','LOGGED_IN','NONCE','SECRET') as $first){
                foreach(array('KEY','SALT') as $second){
                    if(!defined("{$first}_{$second}"))continue;
                    $value=constant("{$first}_{$second}");
                    $duplicated[$value]=isset($duplicated[$value]);
                }
            }
            $duplicated['put your unique phrase here']=true;
            if(function_exists('__'))$duplicated[__('put your unique phrase here')]=true;
            if(empty($duplicated[SECRET_KEY]))$ready=true;
        }
        if(!$ready){
            $siteKey=function_exists('get_site_option')?get_site_option('secret_key'):get_option('secret_key');
            // WordPress treats '' and '0' as absent (`if (!$values['key'])`) and would generate and
            // persist replacement material; only genuinely usable provisioned values are accepted.
            if(is_string($siteKey)&&trim($siteKey)!==''&&$siteKey!=='0')$ready=true;
        }
        if(!$ready)throw new \RuntimeException('finance_reconciliation_evidence_unavailable');
        $salt=wp_salt(self::DOMAIN);
        if(!is_string($salt)||$salt==='')throw new \RuntimeException('finance_reconciliation_evidence_unavailable');
        self::$provisionedSalt=$salt;
        return $salt;
    }

    /** The keyed digest of a caller-supplied idempotency key. */
    public static function commandKey(string $key):string{
        $key=trim($key);
        if($key==='')throw new \InvalidArgumentException('Valid idempotency key required');
        return hash_hmac('sha256','command:'.$key,self::salt());
    }
    /** The keyed digest of a command's material payload. */
    public static function payload(array $facts):string{
        return hash_hmac('sha256','payload:'.self::canonical($facts),self::salt());
    }
    /** The keyed digest of one evidence reference (never the reference itself). */
    public static function evidence(string $reference):string{
        $reference=trim($reference);
        if($reference==='')throw new \InvalidArgumentException('Evidence reference required');
        return hash_hmac('sha256','evidence:'.$reference,self::salt());
    }
    /** §8.3: the keyed digest over one declared field order. */
    public static function derivation(array $fields,array $values):string{
        $ordered=array();
        foreach($fields as $field)$ordered[$field]=$values[$field]??null;
        return hash_hmac('sha256','derivation:'.self::canonical($ordered),self::salt());
    }
    /** §15.7: the derived audit key of one audited Finance row. */
    public static function auditKey(string $commandKeyDigest,string $aggregate,int $aggregateId):string{
        return hash_hmac('sha256','audit:'.$commandKeyDigest.':'.$aggregate.':'.$aggregateId,self::salt());
    }
    /** The attributable audit key of one refused-command replay occurrence on an existing exception. */
    public static function refusalOccurrenceKey(string $commandKeyDigest,string $aggregate,int $aggregateId,int $occurrenceSequence):string{
        return hash_hmac('sha256','refusal_occurrence:'.$commandKeyDigest.':'.$aggregate.':'.$aggregateId.':'.$occurrenceSequence,self::salt());
    }
    /** §15.7/§17: the derived outbox key, the same idiom `RecurringOutboxRepository::intentKey()` uses. */
    public static function intentKey(string $aggregate,int $aggregateId,string $intent):string{
        return hash_hmac('sha256','finance_intent:'.$aggregate.':'.$aggregateId.':'.$intent,self::salt());
    }
    /** §13.2: the derived fingerprint that converges a repeated exception on one durable row. */
    public static function fingerprint(string $reasonCode,array $scope):string{
        return hash_hmac('sha256','exception:'.$reasonCode.':'.self::canonical($scope),self::salt());
    }
    /** A deterministic, order-stable serialisation of a fact array. */
    private static function canonical(array $facts):string{
        $normalise=static function(mixed $value)use(&$normalise):mixed{
            if(is_array($value)){$out=array();foreach($value as $key=>$item)$out[(string)$key]=$normalise($item);if(!array_is_list($out))ksort($out);return $out;}
            if(is_bool($value))return $value?'1':'0';
            if($value===null)return null;
            return is_int($value)?$value:(string)$value;
        };
        return json_encode($normalise($facts),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) ?: '';
    }
}
