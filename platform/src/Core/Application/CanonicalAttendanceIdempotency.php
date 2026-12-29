<?php
namespace Delnavazan\Platform\Core\Application;

/** Digest-only attendance intake/command/evidence boundary; raw keys and raw references never persist. */
final class CanonicalAttendanceIdempotency {
    public static function key(string $key):string{
        if(trim($key)==='')throw new \InvalidArgumentException('Idempotency key required');
        return hash_hmac('sha256','canonical_attendance_key:'.$key,wp_salt('dzn_canonical_attendance'));
    }
    public static function payload(array $payload):string{
        ksort($payload);
        return hash_hmac('sha256',wp_json_encode($payload,JSON_UNESCAPED_SLASHES),wp_salt('dzn_canonical_attendance'));
    }
    public static function evidence(string $reference):string{
        if(trim($reference)==='')throw new \InvalidArgumentException('Evidence reference required');
        return hash_hmac('sha256','canonical_attendance_evidence:'.$reference,wp_salt('dzn_canonical_attendance'));
    }
    /**
     * Verified provider scope digest, marked so new scope metadata can never be confused with a
     * legacy provider-session digest or per-event provenance. Meet uses the same keyed conference
     * reference digest as pre-upgrade provenance (truncated) so mixed legacy+marked evidence for one
     * authorized conference normalizes to one assessment group.
     */
    public static function providerScope(string $providerCode,string $reference):string{
        if(trim($providerCode)===''||trim($reference)==='')throw new \InvalidArgumentException('Provider scope reference required');
        $digest=$providerCode==='google_meet'
            ?self::evidence($reference)
            :hash_hmac('sha256','canonical_attendance_scope:'.$providerCode.':'.$reference,wp_salt('dzn_canonical_attendance'));
        return 's'.substr($digest,0,63);
    }
    public static function isProviderScopeDigest(string $digest):bool{
        return preg_match('/^s[a-f0-9]{63}$/D',$digest)===1;
    }
    public static function isLegacyDigest(string $digest):bool{
        return preg_match('/^[a-f0-9]{64}$/D',$digest)===1;
    }
    /** Provider event keys and payloads are digested independently so conflicts are detectable. */
    public static function providerEventKey(string $key):string{
        if(trim($key)==='')throw new \InvalidArgumentException('Provider event key required');
        return hash_hmac('sha256','canonical_attendance_event_key:'.$key,wp_salt('dzn_canonical_attendance'));
    }
    public static function providerPayload(string $key):string{
        if(trim($key)==='')throw new \InvalidArgumentException('Provider payload key required');
        return hash_hmac('sha256','canonical_attendance_payload:'.$key,wp_salt('dzn_canonical_attendance'));
    }
}
