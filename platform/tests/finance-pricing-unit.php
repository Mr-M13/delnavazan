<?php
/** Pure unit coverage for the shared regional pricing rules. */

namespace Delnavazan\Platform\Core\Application\Finance\Pricing {
    /**
     * Test double for the DB-backed regional authority.
     *
     * `IntroPricingService` accepts the concrete service, so the test declares the double in the
     * same namespace and never loads the real repository reader.
     *
     * The double resolves through the real `RegionalPricingRule` selection, so the activation gate
     * this file proves is the production rule and not a re-implementation. Rows are declared as
     * objects carrying `id`, `region_code`, `currency`, `standard_amount_minor`,
     * `introductory_mode`, `introductory_amount_minor`, `effective_from` and `effective_until`.
     */
    final class RegionalPricingService {
        /** @var array<string,list<object>> */
        public static array $rows = array();
        public function activeForRegion( string $region, ?string $asOf = null ): ?array {
            $row = RegionalPricingRule::selectEffective( self::$rows[ $region ] ?? array(), RegionalPricingRule::instant( $asOf ) );
            if ( $row === null ) return null;
            return array(
                'price_id' => (int) $row->id,
                'region_code' => (string) $row->region_code,
                'currency' => (string) $row->currency,
                'standard_amount_minor' => (int) $row->standard_amount_minor,
                'introductory_mode' => (string) $row->introductory_mode,
                'introductory_amount_minor' => $row->introductory_amount_minor === null ? null : (int) $row->introductory_amount_minor,
                'effective_from' => (string) $row->effective_from,
            );
        }
    }
}

namespace {
    use Delnavazan\Platform\Core\Application\Finance\Pricing\IntroPricingService;
    use Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney;
    use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingRule;
    use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingService;
    use Delnavazan\Platform\Core\Application\CommercialRule;

    $root = dirname(__DIR__);
    require_once $root . '/src/Core/Application/Finance/Pricing/PricingMoney.php';
    require_once $root . '/src/Core/Application/Finance/Pricing/RegionalPricingRule.php';
    require_once $root . '/src/Core/Application/Finance/Pricing/IntroPricingService.php';
    require_once $root . '/src/Core/Application/CommercialRule.php';

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
    $throws = static function (callable $fn, string $message) use ($assert): void {
        try { $fn(); } catch (InvalidArgumentException) { return; }
        throw new RuntimeException($message);
    };

    $assert(PricingMoney::toMinor('40.00', 'AUD') === 4000, 'AUD 40.00 must be 4000 minor units');
    $assert(PricingMoney::toMinor('40', 'AUD') === 4000, 'AUD 40 must be 4000 minor units');
    $assert(PricingMoney::toMinor('۱۲۰٫۵۰', 'EUR') === 12050, 'Persian digits and decimal separator must convert exactly');
    $assert(PricingMoney::toMinor('1,200,000', 'TOM') === 1200000, 'Toman accepts grouped whole units');
    $assert(PricingMoney::toMinor('40,50', 'AUD') === 4050, 'A decimal comma must be 40.50, never 4050.00');
    $assert(PricingMoney::toMinor('40,5', 'AUD') === 4050, 'A single decimal comma digit must be padded, not treated as thousands');
    $assert(PricingMoney::toMinor('1,200.50', 'AUD') === 120050, 'A dot decimal with comma thousands must convert exactly');
    $assert(PricingMoney::toMinor('1.200,50', 'AUD') === 120050, 'A comma decimal with dot thousands must convert exactly');
    $assert(PricingMoney::toMinor('1,200,000', 'AUD') === 120000000, 'Grouped whole units must convert exactly');
    $assert(PricingMoney::toMinor('1.200.000', 'AUD') === 120000000, 'Dot-grouped whole units must convert exactly');
    $throws(static fn() => PricingMoney::toMinor('1,2345', 'AUD'), 'Malformed thousands grouping must be refused, never multiplied');
    $throws(static fn() => PricingMoney::toMinor('12,34,567', 'AUD'), 'Non-three-digit thousands grouping must be refused');
    $assert(PricingMoney::minorDigits('HUF') === 2, 'HUF is a two-decimal currency for Stripe');
    $assert(PricingMoney::minorDigits('ISK') === 2, 'ISK is a two-decimal currency for Stripe');
    $assert(PricingMoney::fromMinor(4000, 'AUD') === '40.00', 'AUD minor units must present two decimals');
    $assert(PricingMoney::fromMinor(4500000, 'TOM') === '4500000', 'Toman must present whole units');
    $assert(PricingMoney::format(9007199254740993, 'AUD') === 'A$90,071,992,547,409.93', 'Formatting must not lose precision above 2^53');
    $assert(PricingMoney::format(9007199254740993, 'TOM') === '9,007,199,254,740,993 Toman', 'Whole-unit formatting must group the exact integer');
    $assert(PricingMoney::format(190000, 'SEK') === '1,900.00 kr', 'A suffix currency must present its unit after the amount');
    $assert(PricingMoney::format(21000, 'SEK', true) === '۲۱۰.۰۰ kr', 'A suffix currency must keep the suffix in Persian presentation');
    $assert(PricingMoney::format(28000, 'JPY') === '¥28,000', 'A zero-decimal currency must present whole units');
    $assert(PricingMoney::format(67000, 'AED') === 'AED670.00', 'A currency without a short symbol must use its code as the prefix');
    $throws(static fn() => PricingMoney::toMinor('40.001', 'AUD'), 'Sub-minor precision must be refused, never rounded');
    $throws(static fn() => PricingMoney::toMinor('40.5', 'TOM'), 'Toman must refuse fractional units');
    $throws(static fn() => PricingMoney::toMinor('', 'AUD'), 'Empty price must be refused');

    $assert(RegionalPricingRule::currencyForRegion('AU') === 'AUD', 'Preserved AU→AUD mapping');
    $assert(RegionalPricingRule::currencyForRegion('GB') === 'GBP', 'Preserved GB→GBP mapping');
    $assert(RegionalPricingRule::COUNTRY_TO_REGION['DE'] === 'EU', 'Country-to-region mapping must be preserved');
    $assert(RegionalPricingRule::DEFAULT_REGION === 'US', 'Unsupported countries must default to the US price region.');
    $assert(RegionalPricingRule::regionForCountry('AU') === 'AU', 'A directly supported country must keep its own region.');
    $assert(RegionalPricingRule::regionForCountry('de') === 'EU', 'A mapped euro country must resolve EU case-insensitively.');
    $assert(RegionalPricingRule::regionForCountry('IR') === 'US', 'A country without a linked price must fall back to US.');
    $assert(RegionalPricingRule::regionForCountry('HR') === 'EU', 'A country that adopted the euro must map to the euro region.');
    $assert(RegionalPricingRule::regionForCountry('NG') === 'US', 'A country outside the linked map must fall back to US rather than invent a region.');
    $assert(RegionalPricingRule::regionForCountry('') === 'US', 'An empty country must fall back to US.');
    $assert(RegionalPricingRule::supportsCountry('AU') === true, 'A supported country must be recognised before a fallback.');
    $assert(RegionalPricingRule::supportsCountry('de') === true, 'A mapped euro country must be recognised case-insensitively.');
    $assert(RegionalPricingRule::supportsCountry('') === false, 'An empty country is not a supported region.');
    $assert(RegionalPricingRule::supportsCountry('IR') === false, 'A country without a linked price is not a supported region.');

    // The catalogue and the regional price authority must never disagree about a region.
    $assert(CommercialRule::REGIONS === RegionalPricingRule::REGIONS, 'The commercial region map must stay identical to the regional price authority.');
    $assert(array_values(array_diff(RegionalPricingRule::CURRENCIES, CommercialRule::CURRENCIES)) === array('TOM'), 'The commercial currency list must expose every regional currency and no Toman.');

    $assert(RegionalPricingRule::currencyForRegion('SE') === 'SEK', 'A major-currency region must resolve its own currency.');
    $assert(RegionalPricingRule::regionForCountry('SE') === 'SE', 'A region with its own currency must keep its own region.');
    $assert(RegionalPricingRule::regionForCountry('CH') === 'CH', 'Switzerland must price in CHF rather than the euro area.');
    $assert(RegionalPricingRule::suggestedStandardAmountMinor('AUD') === 28000, 'The AUD suggestion must be the anchor rounded up to a round ten.');
    $assert(RegionalPricingRule::suggestedStandardAmountMinor('JPY') === 28000, 'A zero-decimal suggestion must round in whole units.');
    // Every suggestion is a round number and stays inside the Australian-dollar band the operator
    // asked for, so a prefilled region can never land far outside the intended price.
    foreach (RegionalPricingRule::REGIONS as $code => $currency) {
        $minor = RegionalPricingRule::suggestedStandardAmountMinor($currency);
        $major = (float) PricingMoney::fromMinor($minor, $currency);
        $assert($minor > 0 && fmod(round($major), 10.0) === 0.0, 'A suggested price must end with a zero: ' . $code);
        $rate = (float) (RegionalPricingRule::AUD_TO_CURRENCY[$currency] ?? 1.0);
        $aud = $major / $rate;
        $assert($aud >= 250.0 && $aud <= 300.0, 'A suggested price must stay inside the AUD 250-300 band: ' . $code);
    }

    $free = RegionalPricingRule::standardPrice(array('region_code' => 'AU', 'currency' => 'AUD', 'standard_price' => '40.00', 'introductory_mode' => 'free'));
    $assert($free['standard_amount_minor'] === 4000 && $free['introductory_amount_minor'] === null, 'Free introduction carries no amount');
    $assert(RegionalPricingRule::introductoryAmountMinor('free', 9999) === 0, 'Free introduction is always zero even if a stale amount is supplied');
    $paid = RegionalPricingRule::standardPrice(array('region_code' => 'GB', 'currency' => 'GBP', 'standard_price' => '60.00', 'introductory_mode' => 'paid', 'introductory_price' => '15.00'));
    $assert($paid['introductory_amount_minor'] === 1500, 'Paid introduction keeps its exact configured amount');
    $throws(static fn() => RegionalPricingRule::standardPrice(array('region_code' => 'AU', 'currency' => 'USD', 'standard_price' => '40.00')), 'Currency must match the region');
    $throws(static fn() => RegionalPricingRule::standardPrice(array('region_code' => 'GB', 'currency' => 'GBP', 'standard_price' => '60.00', 'introductory_mode' => 'paid', 'introductory_price' => '')), 'Paid introduction requires an amount');

    // The same standard amount is selected for every Course in a region because the rule has no
    // instrument/course parameter at all. Different regions may configure different amounts.
    $au = RegionalPricingRule::standardPrice(array('region_code' => 'AU', 'currency' => 'AUD', 'standard_price' => '40.00'));
    $us = RegionalPricingRule::standardPrice(array('region_code' => 'US', 'currency' => 'USD', 'standard_price' => '55.00'));
    $assert($au['standard_amount_minor'] !== $us['standard_amount_minor'], 'Different manually configured regions may use different prices');
    $assert(!array_key_exists('course_id', $au) && !array_key_exists('instrument_id', $au), 'Standard pricing must not be keyed by Course or Instrument');

    // ---------------------------------------------------------------- the effective-dated gate
    $priceRow = static function (int $id, string $region, string $currency, int $standard, string $mode, ?int $intro, string $from, ?string $until = null): object {
        return (object) array(
            'id' => $id, 'region_code' => $region, 'currency' => $currency,
            'standard_amount_minor' => $standard, 'introductory_mode' => $mode,
            'introductory_amount_minor' => $intro, 'effective_from' => $from, 'effective_until' => $until,
        );
    };

    $assert(RegionalPricingRule::instant('2026-12-01 00:00:00') === '2026-12-01 00:00:00', 'A supplied evaluation instant must be kept verbatim');
    $throws(static fn() => RegionalPricingRule::instant('2026-02-31 00:00:00'), 'An impossible calendar instant must be refused, never compared as text');
    $throws(static fn() => RegionalPricingRule::instant('2026-12-01'), 'A date without a time must be refused');

    $floor = $priceRow(1, 'AU', 'AUD', 25000, 'paid', 4000, '2026-01-01 00:00:00', '2026-12-01 00:00:00');
    $raised = $priceRow(2, 'AU', 'AUD', 25000, 'paid', 9000, '2026-12-01 00:00:00');
    // `effective_from` is an activation gate. The instant before the boundary still resolves the
    // earlier row; the boundary itself is inclusive on the new row and exclusive on the old one.
    $assert(RegionalPricingRule::selectEffective(array($raised, $floor), '2026-11-30 23:59:59')->id === 1, 'A price must not be selected before its effective time');
    $assert(RegionalPricingRule::selectEffective(array($raised, $floor), '2026-12-01 00:00:00')->id === 2, 'The effective instant itself must select the new price');
    $assert(RegionalPricingRule::selectEffective(array($raised, $floor), '2099-01-01 00:00:00')->id === 2, 'An open-ended row must stay in force');
    $futureOnly = $priceRow(3, 'NZ', 'NZD', 25000, 'paid', 7000, '2027-01-01 00:00:00');
    $assert(RegionalPricingRule::selectEffective(array($futureOnly), '2026-11-30 00:00:00') === null, 'A region holding only a future-dated price has no price in force yet');
    $assert(RegionalPricingRule::selectEffective(array($futureOnly), '2027-01-01 00:00:00')->id === 3, 'A future-dated price activates at its own effective instant');
    // A same-instant amendment wins on id, so a correction recorded inside the same second is not
    // shadowed by the row it replaced.
    $assert(RegionalPricingRule::selectEffective(array($priceRow(4, 'AU', 'AUD', 25000, 'paid', 4000, '2026-06-01 00:00:00'), $priceRow(5, 'AU', 'AUD', 25000, 'paid', 7000, '2026-06-01 00:00:00')), '2026-06-02 00:00:00')->id === 5, 'A same-instant amendment must win on its row id');

    // One booking request's contact country is the only input to region selection.
    final class IntroPricingUnitWpdb {
        public string $prefix = 'wp_';
        /** @var array<int,list<array{id:int,country:string}>> */
        public array $snapshots = array();
        private array $args = array();
        public function prepare( string $sql, ...$args ): string { $this->args = $args; return $sql; }
        public function get_row( string $sql ): ?object {
            $id = (int) ( $this->args[0] ?? 0 );
            $rows = $this->snapshots[ $id ] ?? array();
            if ( $rows === array() ) return null;
            // Reproduce the two reads the production query can perform: pinned to snapshot 1, or
            // the latest snapshot of the request. Pinning to 1 must never silently win.
            $row = str_contains( $sql, 'snapshot_sequence=1' ) ? $rows[0] : $rows[ count( $rows ) - 1 ];
            return (object) array( 'id' => $id, 'country' => (string) $row['country'], 'contact_snapshot_id' => (int) $row['id'] );
        }
    }
    $wpdb = new IntroPricingUnitWpdb();
    $wpdb->snapshots = array(
        101 => array( array( 'id' => 901, 'country' => 'IR' ) ),
        102 => array( array( 'id' => 902, 'country' => 'AU' ) ),
        // A corrected contact: the original request said IR, the latest snapshot says AU.
        103 => array( array( 'id' => 903, 'country' => 'IR' ), array( 'id' => 904, 'country' => 'AU' ) ),
    );
    $GLOBALS['wpdb'] = $wpdb;

    // An unmapped country (IR is not a linked price region) uses the US/USD authority for both
    // presentation and finance. A paid US introduction must therefore create a USD obligation.
    RegionalPricingService::$rows = array(
        'AU' => array( $priceRow(11, 'AU', 'AUD', 25000, 'paid', 4000, '2026-01-01 00:00:00') ),
        'US' => array( $priceRow(12, 'US', 'USD', 25000, 'paid', 5000, '2026-01-01 00:00:00') ),
    );
    $unmapped = ( new IntroPricingService() )->forBooking( 101 );
    $assert($unmapped['configured'] === true && $unmapped['mode'] === RegionalPricingRule::INTRO_PAID && $unmapped['amount_minor'] === 5000 && $unmapped['currency'] === 'USD' && $unmapped['region_code'] === 'US', 'An unmapped country must resolve the US/USD price region.');

    // A newly supported currency has no administrator price yet. It must borrow the documented
    // US default instead of turning a paid introduction into a free one.
    $wpdb->snapshots[106] = array( array( 'id' => 906, 'country' => 'SE' ) );
    $pricedByDefault = ( new IntroPricingService() )->forBooking( 106 );
    $assert($pricedByDefault['configured'] === true && $pricedByDefault['currency'] === 'USD' && $pricedByDefault['region_code'] === 'US', 'A supported region without a saved price must fall back to the US default, never to a free introduction.');

    // A mapped country still resolves its exact regional authority, including a paid gate.
    $mapped = ( new IntroPricingService() )->forBooking( 102 );
    $assert($mapped['configured'] === true && $mapped['mode'] === RegionalPricingRule::INTRO_PAID && $mapped['amount_minor'] === 4000 && $mapped['currency'] === 'AUD' && $mapped['region_code'] === 'AU', 'A mapped country must resolve its regional introduction.');

    // A corrected country is priced from the latest snapshot, like every other read surface. The
    // superseded snapshot still says IR, so reading snapshot 1 would charge the USD default.
    $corrected = ( new IntroPricingService() )->forBooking( 103 );
    $assert($corrected['region_code'] === 'AU' && $corrected['currency'] === 'AUD' && $corrected['amount_minor'] === 4000, 'A corrected contact country must be priced from the latest snapshot, never from the superseded region.');
    $assert($corrected['price_id'] === 11 && $corrected['price_effective_from'] === '2026-01-01 00:00:00', 'The quote must name the effective-dated price row it selected.');
    $assert($corrected['contact_snapshot_id'] === 904, 'The quote must name the contact snapshot it priced from.');

    // A missing default authority keeps the existing free fallback and names the default region.
    RegionalPricingService::$rows = array();
    $unconfigured = ( new IntroPricingService() )->forBooking( 101 );
    $assert($unconfigured['mode'] === RegionalPricingRule::INTRO_FREE && $unconfigured['amount_minor'] === 0 && $unconfigured['region_code'] === 'US', 'A missing US authority must keep the free fallback for an unmapped country.');
    $assert($unconfigured['price_id'] === 0 && $unconfigured['price_effective_from'] === null, 'A free fallback must never claim a selected price row.');
    $mappedMissing = ( new IntroPricingService() )->forBooking( 102 );
    $assert($mappedMissing['mode'] === RegionalPricingRule::INTRO_FREE && $mappedMissing['region_code'] === 'AU', 'A missing mapped authority must keep its region code and the free fallback.');

    // ---------------------------------------------------------------- effective-dated quoting
    RegionalPricingService::$rows = array(
        'AU' => array( $raised, $floor, $futureOnly ),
        // Only a future-dated NZ price exists: nothing is in force yet.
        'NZ' => array( $futureOnly ),
    );
    $beforeBoundary = ( new IntroPricingService() )->forBooking( 102, '2026-11-30 23:59:59' );
    $assert($beforeBoundary['amount_minor'] === 4000 && $beforeBoundary['price_id'] === 1 && $beforeBoundary['priced_at'] === '2026-11-30 23:59:59', 'A quote before the boundary must use the price in force then, not the later one.');
    $atBoundary = ( new IntroPricingService() )->forBooking( 102, '2026-12-01 00:00:00' );
    $assert($atBoundary['amount_minor'] === 9000 && $atBoundary['price_id'] === 2, 'A quote at the boundary must use the newly effective price.');

    // A future-dated price is never quoted early. With only a scheduled price in force nothing has
    // been activated yet, so the region keeps the free fallback instead of the future amount.
    $wpdb->snapshots[105] = array( array( 'id' => 905, 'country' => 'NZ' ) );
    $scheduledOnly = ( new IntroPricingService() )->forBooking( 105, '2026-11-30 00:00:00' );
    $assert($scheduledOnly['mode'] === RegionalPricingRule::INTRO_FREE && $scheduledOnly['amount_minor'] === 0 && $scheduledOnly['region_code'] === 'NZ', 'A future-dated regional price must not be selected before its effective time.');
    $activated = ( new IntroPricingService() )->forBooking( 105, '2027-01-01 00:00:00' );
    $assert($activated['mode'] === RegionalPricingRule::INTRO_PAID && $activated['amount_minor'] === 7000 && $activated['price_id'] === 3, 'A scheduled price becomes selectable exactly at its effective instant.');

    // A backdated change is a new version, never a rewrite of the quoted one. The quote captured
    // above keeps its amount and its selected row id; only a quote evaluated after the change sees
    // the newly declared interval.
    $quoted = ( new IntroPricingService() )->forBooking( 102, '2026-06-15 12:00:00' );
    $assert($quoted['amount_minor'] === 4000 && $quoted['price_id'] === 1, 'The quote fixture must start on the original price row.');
    RegionalPricingService::$rows['AU'][] = $priceRow(21, 'AU', 'AUD', 25000, 'paid', 7000, '2026-06-01 00:00:00', '2026-12-01 00:00:00');
    $assert($quoted['amount_minor'] === 4000 && $quoted['price_id'] === 1 && $quoted['currency'] === 'AUD', 'A backdated price change must not rewrite a quote that was already recorded.');
    $requoted = ( new IntroPricingService() )->forBooking( 102, '2026-06-15 12:00:00' );
    $assert($requoted['price_id'] === 21 && $requoted['amount_minor'] === 7000, 'A newly declared interval must be a new version with its own row, so a re-price is visible rather than silent.');
    $earlierInterval = ( new IntroPricingService() )->forBooking( 102, '2026-05-31 23:59:59' );
    $assert($earlierInterval['price_id'] === 1 && $earlierInterval['amount_minor'] === 4000, 'The superseded row must keep answering the instants inside its own recorded interval.');

    unset($GLOBALS['wpdb']);

    echo "finance-pricing-unit: OK\n";
}
