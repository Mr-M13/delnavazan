<?php
namespace Delnavazan\Platform\Core\Application\Finance\Pricing;

/**
 * Structural vocabulary for the single regional student-price authority.
 *
 * A region maps to exactly one currency. The amount is administrator data, never a
 * per-instrument or per-course value. Teacher compensation is a separate Toman authority.
 */
final class RegionalPricingRule {
    public const INTRO_FREE = 'free';
    public const INTRO_PAID = 'paid';
    public const INTRO_MODES = array(self::INTRO_FREE, self::INTRO_PAID);

    /** Preserved Delnavazan region → currency mapping. */
    public const REGIONS = array(
        'AU' => 'AUD', 'NZ' => 'NZD', 'US' => 'USD', 'CA' => 'CAD', 'EU' => 'EUR', 'GB' => 'GBP',
    );

    public const CURRENCIES = array('AUD', 'NZD', 'USD', 'CAD', 'EUR', 'GBP', 'TOM');

    public const REGION_LABELS = array(
        'AU' => array('fa' => 'استرالیا', 'en' => 'Australia'),
        'NZ' => array('fa' => 'نیوزیلند', 'en' => 'New Zealand'),
        'US' => array('fa' => 'ایالات متحده', 'en' => 'United States'),
        'CA' => array('fa' => 'کانادا', 'en' => 'Canada'),
        'EU' => array('fa' => 'منطقهٔ یورو', 'en' => 'Euro area'),
        'GB' => array('fa' => 'بریتانیا', 'en' => 'United Kingdom'),
    );

    /** Preserved country-to-region mapping; country is only an input to region selection. */
    public const COUNTRY_TO_REGION = array(
        'AU' => 'AU', 'NZ' => 'NZ', 'US' => 'US', 'CA' => 'CA', 'GB' => 'GB',
        'DE' => 'EU', 'FR' => 'EU', 'NL' => 'EU', 'ES' => 'EU', 'IT' => 'EU',
        'AT' => 'EU', 'BE' => 'EU', 'IE' => 'EU', 'PT' => 'EU', 'FI' => 'EU',
        'GR' => 'EU', 'LU' => 'EU', 'CY' => 'EU', 'SK' => 'EU', 'SI' => 'EU',
        'EE' => 'EU', 'LV' => 'EU', 'LT' => 'EU',
    );

    /**
     * The currency a country falls back to when it has no supported regional price.
     *
     * Every other country presents and settles in US dollars. The absence of a regional
     * price never blocks a booking request or its Teacher acceptance.
     */
    public const DEFAULT_REGION = 'US';

    /** Resolve one stored ISO country code to a supported price region, defaulting to USD. */
    public static function regionForCountry(string $country): string {
        $country = strtoupper(trim($country));
        return self::COUNTRY_TO_REGION[$country] ?? self::DEFAULT_REGION;
    }

    /** Whether a stored country code names a supported price region. */
    public static function supportsCountry(string $country): bool {
        return isset(self::COUNTRY_TO_REGION[strtoupper(trim($country))]);
    }

    public static function region(string $regionCode): string {
        $region = strtoupper(trim($regionCode));
        if (!isset(self::REGIONS[$region])) throw new \InvalidArgumentException('unsupported_region');
        return $region;
    }

    public static function currencyForRegion(string $regionCode): string {
        return self::REGIONS[self::region($regionCode)];
    }

    /**
     * One evaluation instant as a comparable UTC `Y-m-d H:i:s` string.
     *
     * Selection always happens at an instant: the quote, the checkout and the read that renders a
     * price each resolve against the instant they are evaluated at, never against "whatever row is
     * marked active".
     */
    public static function instant(?string $asOf = null): string {
        $instant = trim((string) ($asOf ?? ''));
        if ($instant === '') return gmdate('Y-m-d H:i:s');
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $instant) !== 1) {
            throw new \InvalidArgumentException('invalid_effective_instant');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $instant, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new \InvalidArgumentException('invalid_effective_instant');
        }
        return $parsed->format('Y-m-d H:i:s');
    }

    /**
     * Whether one recorded price row's declared effective interval contains the instant.
     *
     * `effective_from` is inclusive and `effective_until` is exclusive; a null `effective_until` is
     * open-ended. A row is therefore never selected before its declared effective time, and a
     * superseded row keeps answering the instants that genuinely fall inside its recorded
     * interval instead of being treated as if it had never applied.
     */
    public static function effectiveAt(object $row, string $instant): bool {
        $from = trim((string) ($row->effective_from ?? ''));
        if ($from === '' || $instant < $from) return false;
        $until = $row->effective_until === null ? '' : trim((string) $row->effective_until);
        return $until === '' || $instant < $until;
    }

    /**
     * The one row in force at an instant, from the rows of a single region.
     *
     * The newest declared `effective_from` wins, with the row id breaking a same-instant tie, so an
     * amended price recorded in the same second as its predecessor still takes effect. Returns null
     * when nothing was in force yet — a future-dated row must never be selected early.
     *
     * @param list<object> $rows
     */
    public static function selectEffective(array $rows, string $instant): ?object {
        $selected = null;
        foreach ($rows as $row) {
            if (!self::effectiveAt($row, $instant)) continue;
            if ($selected === null) { $selected = $row; continue; }
            $from = (string) $row->effective_from;
            $best = (string) $selected->effective_from;
            if ($from > $best || ($from === $best && (int) ($row->id ?? 0) > (int) ($selected->id ?? 0))) $selected = $row;
        }
        return $selected;
    }

    public static function currency(string $currency): string {
        $currency = strtoupper(trim($currency));
        if (!in_array($currency, self::CURRENCIES, true)) throw new \InvalidArgumentException('unsupported_currency');
        return $currency;
    }

    /**
     * Validate one administrator-entered standard price.
     *
     * @return array{region_code:string,currency:string,standard_amount_minor:int,introductory_mode:string,introductory_amount_minor:?int}
     */
    public static function standardPrice(array $input): array {
        $region = self::region((string) ($input['region_code'] ?? ''));
        $currency = self::currency((string) ($input['currency'] ?? self::currencyForRegion($region)));
        if ($currency !== self::currencyForRegion($region)) throw new \InvalidArgumentException('currency_region_mismatch');
        $amountMinor = PricingMoney::toMinor((string) ($input['standard_price'] ?? ''), $currency);
        if ($amountMinor < 1) throw new \InvalidArgumentException('standard_price_required');
        $mode = strtolower(trim((string) ($input['introductory_mode'] ?? self::INTRO_FREE)));
        if (!in_array($mode, self::INTRO_MODES, true)) throw new \InvalidArgumentException('invalid_introductory_mode');
        $introMinor = null;
        if ($mode === self::INTRO_PAID) {
            $introMinor = PricingMoney::toMinor((string) ($input['introductory_price'] ?? ''), $currency);
            if ($introMinor < 1) throw new \InvalidArgumentException('introductory_price_required');
        }
        return array(
            'region_code' => $region,
            'currency' => $currency,
            'standard_amount_minor' => $amountMinor,
            'introductory_mode' => $mode,
            'introductory_amount_minor' => $introMinor,
        );
    }

    /** The intro amount is always zero for a free introduction, never a stale paid amount. */
    public static function introductoryAmountMinor(string $mode, ?int $amountMinor): int {
        return $mode === self::INTRO_PAID ? max(0, (int) $amountMinor) : 0;
    }

    public static function introLabel(string $mode, ?int $amountMinor, string $currency, bool $persian = false): string {
        if ($mode !== self::INTRO_PAID) return $persian ? 'کلاس آشنایی رایگان' : 'Free introductory lesson';
        $amount = PricingMoney::format((int) $amountMinor, $currency, $persian);
        return $persian ? 'کلاس آشنایی ' . $amount : 'Introductory lesson ' . $amount;
    }
}
