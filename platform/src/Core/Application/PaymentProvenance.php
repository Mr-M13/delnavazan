<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * The controlled provenance of one payment fact.
 *
 * A provider mode is written at ingestion time and never inferred later. `live` is a verified live
 * provider account, `test` is a verified Stripe test/sandbox account, `manual` is an offline payment
 * recorded by staff, `platform` is a zero-value platform promotion, and `unknown` is a historical row
 * whose provenance cannot be proven. A test or unproven row is evidence, never live revenue.
 */
final class PaymentProvenance {
    public const TEST='test';
    public const LIVE='live';
    public const MANUAL='manual';
    public const PLATFORM='platform';
    public const UNKNOWN='unknown';

    /** The only modes a provider fact may carry when it is ingested. */
    public const PROVIDER_MODES=array(self::TEST,self::LIVE);
    /** Every controlled value the persistence column may hold. */
    public const MODES=array(self::TEST,self::LIVE,self::MANUAL,self::PLATFORM,self::UNKNOWN);
    /** Modes that count as real (non-test) money in reporting and statement eligibility. */
    public const LIVE_REVENUE_MODES=array(self::LIVE,self::MANUAL,self::PLATFORM);

    /** A provider fact must prove test or live mode; anything else fails closed. */
    public static function providerMode(string $value):string{
        $mode=strtolower(trim($value));
        if(!in_array($mode,self::PROVIDER_MODES,true))throw new \InvalidArgumentException('Controlled provider mode required');
        return $mode;
    }

    /** A persisted value is one of the controlled modes, including the explicit historical unknown. */
    public static function storedMode(string $value):string{
        $mode=strtolower(trim($value));
        if(!in_array($mode,self::MODES,true))throw new \InvalidArgumentException('Controlled payment provenance required');
        return $mode;
    }

    /** Only a live, staff-recorded or zero-value platform fact may reach a live total. */
    public static function isLiveRevenue(?string $mode):bool{
        return in_array(strtolower(trim((string)$mode)),self::LIVE_REVENUE_MODES,true);
    }

    /** SQL predicate for a literal column, kept in one place so every revenue read agrees. */
    public static function liveRevenueSql(string $column):string{
        return $column." IN ('live','manual','platform')";
    }
}
