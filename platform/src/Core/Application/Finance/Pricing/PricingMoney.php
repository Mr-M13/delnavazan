<?php
namespace Delnavazan\Platform\Core\Application\Finance\Pricing;

/**
 * Exact money conversion for administrator-entered finance values.
 *
 * Delnavazan stores money as integer minor units. Administrators type normal currency
 * units ("40.00", "۲۵۰", "1,200,000"). This class is deliberately dependency-free so the
 * same conversion is used by the public pricing surface, checkout and administration.
 */
final class PricingMoney {
    /**
     * Currencies whose minor unit is not two decimal places.
     *
     * HUF and ISK are two-decimal currencies for Stripe even though their cash convention can be
     * zero-decimal; treating them as zero-decimal would silently multiply an entered price by 100.
     */
    private const ZERO_DIGIT_CURRENCIES = array('TOM', 'IRR', 'JPY', 'KRW', 'VND', 'CLP');

    public static function minorDigits(string $currency): int {
        $currency = strtoupper(trim($currency));
        if (in_array($currency, self::ZERO_DIGIT_CURRENCIES, true)) return 0;
        return 2;
    }

    /**
     * Normalise Persian/Arabic digits and common thousands/decimal separators.
     *
     * A comma is a decimal separator only when it is the sole separator and the trailing group has
     * one or two digits ("40,50" => 40.50). Otherwise a comma or dot is a thousands separator and
     * must form complete three-digit groups. Ambiguous or malformed grouping is left in place so
     * `toMinor()` refuses it instead of silently turning "1,2345" into 12345.
     */
    public static function normalizeNumber(string $value): string {
        $value = trim($value);
        $value = strtr($value, array(
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.', '٬' => '', '،' => '', "\u{200f}" => '', "\u{200e}" => '',
        ));
        $value = preg_replace('/\s+/u', '', $value) ?? $value;
        $dot = strrpos($value, '.');
        $comma = strrpos($value, ',');
        if ($dot !== false && $comma !== false) {
            if ($dot > $comma) {
                $whole = substr($value, 0, $dot);
                $grouped = self::stripThousands($whole, ',');
                return $grouped === null ? $value : $grouped . substr($value, $dot);
            }
            if (substr_count($value, ',') !== 1) return $value;
            $whole = substr($value, 0, $comma);
            $grouped = self::stripThousands($whole, '.');
            return $grouped === null ? $value : $grouped . '.' . substr($value, $comma + 1);
        }
        if ($comma !== false) {
            $parts = explode(',', $value);
            $last = (string) end($parts);
            if (count($parts) === 2 && preg_match('/^-?\d+$/', $parts[0]) === 1 && $last !== '' && strlen($last) <= 2) {
                return $parts[0] . '.' . $last;
            }
            return self::stripThousands($value, ',') ?? $value;
        }
        if ($dot !== false && substr_count($value, '.') > 1) {
            return self::stripThousands($value, '.') ?? $value;
        }
        return $value;
    }

    /** Remove a thousands separator only when every group after the first has exactly three digits. */
    private static function stripThousands(string $value, string $separator): ?string {
        $parts = explode($separator, $value);
        if (count($parts) < 2) return $value;
        $first = array_shift($parts);
        if (preg_match('/^-?\d{1,3}$/', $first) !== 1) return null;
        foreach ($parts as $part) if (preg_match('/^\d{3}$/', $part) !== 1) return null;
        return str_replace($separator, '', $value);
    }

    /**
     * Convert a human-entered amount to exact minor units.
     *
     * @throws \InvalidArgumentException when the amount is not exact for the currency.
     */
    public static function toMinor(string $value, string $currency): int {
        $currency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) throw new \InvalidArgumentException('invalid_currency');
        $number = self::normalizeNumber($value);
        if ($number === '' || preg_match('/^-?\d+(?:\.\d+)?$/D', $number) !== 1) throw new \InvalidArgumentException('invalid_amount');
        $negative = str_starts_with($number, '-');
        if ($negative) $number = substr($number, 1);
        $digits = self::minorDigits($currency);
        $parts = explode('.', $number, 2);
        $whole = ltrim($parts[0], '0');
        if ($whole === '') $whole = '0';
        $fraction = $parts[1] ?? '';
        if ($digits === 0) {
            if ($fraction !== '' && trim($fraction, '0') !== '') throw new \InvalidArgumentException('amount_requires_whole_units');
            $fraction = '';
        } else {
            if (strlen($fraction) > $digits) throw new \InvalidArgumentException('amount_has_too_many_decimals');
            $fraction = str_pad($fraction, $digits, '0');
        }
        $minor = $whole . $fraction;
        if (strlen($minor) > 18) throw new \InvalidArgumentException('amount_out_of_range');
        $amount = (int) $minor;
        return $negative ? -$amount : $amount;
    }

    /** Present an exact minor-unit amount in normal currency units. */
    public static function fromMinor(int $minor, string $currency): string {
        $digits = self::minorDigits($currency);
        $negative = $minor < 0;
        $minor = abs($minor);
        if ($digits === 0) return ($negative ? '-' : '') . (string) $minor;
        $divisor = 10 ** $digits;
        $whole = intdiv($minor, $divisor);
        $fraction = str_pad((string) ($minor % $divisor), $digits, '0', STR_PAD_LEFT);
        return ($negative ? '-' : '') . $whole . '.' . $fraction;
    }

    public static function format(int $minor, string $currency, bool $persian = false): string {
        $amount = self::fromMinor($minor, $currency);
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        // Group the exact decimal string; casting to float loses precision above 2^53.
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        if ($fraction !== '') $grouped .= '.' . $fraction;
        $symbols = array(
            'AUD' => 'A$', 'NZD' => 'NZ$', 'USD' => 'US$', 'CAD' => 'C$', 'EUR' => '€', 'GBP' => '£',
            'SEK' => 'kr', 'NOK' => 'kr', 'DKK' => 'kr', 'CHF' => 'CHF', 'PLN' => 'zł', 'CZK' => 'Kč',
            'HUF' => 'Ft', 'RON' => 'lei', 'JPY' => '¥', 'KRW' => '₩', 'CNY' => 'CN¥', 'HKD' => 'HK$',
            'SGD' => 'S$', 'INR' => '₹', 'AED' => 'AED', 'SAR' => 'SAR', 'ILS' => '₪', 'TRY' => '₺',
            'ZAR' => 'R', 'BRL' => 'R$', 'MXN' => 'MX$', 'TOM' => 'تومان',
        );
        // Nordic and Central-European currencies are written after the amount, not before it.
        $suffix = array('SEK', 'NOK', 'DKK', 'PLN', 'CZK', 'HUF', 'RON');
        $code = strtoupper($currency);
        $symbol = $symbols[$code] ?? $code;
        $unit = in_array($code, $suffix, true) ? $grouped . ' ' . $symbol : $symbol . $grouped;
        if ($persian) {
            $persianDigits = array('0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹');
            $grouped = strtr($grouped, $persianDigits);
            if ($code === 'TOM') return $grouped . ' تومان';
            return in_array($code, $suffix, true) ? $grouped . ' ' . $symbol : $symbol . $grouped;
        }
        return $code === 'TOM' ? $grouped . ' Toman' : $unit;
    }
}
