<?php

namespace Tekkenking\Sheetload;

use Illuminate\Support\Str;

/** Reads amounts as people write them: "1,500", "₦1,500.00", "NGN 1 500", "(1,500)". */
class Number
{
    /** The codes of ISO 4217, and at the end those withdrawn since 2021, which older files still hold. */
    public const CURRENCIES = [
        'AED', 'AFN', 'ALL', 'AMD', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BHD', 'BIF', 'BMD',
        'BND', 'BOB', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC',
        'CUP', 'CVE', 'CZK', 'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL',
        'GHS', 'GIP', 'GMD', 'GNF', 'GTQ', 'GYD', 'HKD', 'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR',
        'ISK', 'JMD', 'JOD', 'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW', 'KWD', 'KYD', 'KZT', 'LAK', 'LBP',
        'LKR', 'LRD', 'LSL', 'LYD', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK',
        'MXN', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'OMR', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR',
        'PLN', 'PYG', 'QAR', 'RON', 'RSD', 'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE',
        'SOS', 'SRD', 'SSP', 'STN', 'SVC', 'SYP', 'SZL', 'THB', 'TJS', 'TMT', 'TND', 'TOP', 'TRY', 'TTD', 'TWD',
        'TZS', 'UAH', 'UGX', 'USD', 'UYU', 'UZS', 'VED', 'VES', 'VND', 'VUV', 'WST', 'XAF', 'XCD', 'XCG', 'XOF',
        'XPF', 'YER', 'ZAR', 'ZMW', 'ZWG',
        'ANG', 'BGN', 'CUC', 'HRK', 'SLL', 'ZWL',
    ];

    /**
     * For use in map(), when it has to compare or add up. Null when the cell is empty.
     *
     * @return int|float|string|null a text only when the number has more than the 15 digits PHP and Excel keep
     */
    public static function parse(mixed $value): int|float|string|null
    {
        if ($value === null || is_int($value) || is_float($value) || trim((string) $value) === '') {
            return is_string($value) ? null : $value;
        }

        return self::small(self::clean((string) $value) ?? throw new SheetloadException('"'.Str::limit((string) $value, 50).'" is not clearly a number.'));
    }

    /** "₦1,500.00" as a plain "1500.00", or null when it is not clearly a number. */
    public static function clean(string $text): ?string
    {
        if (is_numeric($text)) {
            return $text;
        }

        // U+2212 is the minus of typesetters, and of some banks
        $text = preg_replace('/\s+/u', ' ', Str::trim(str_replace("\u{2212}", '-', mb_scrub($text, 'UTF-8'))));
        $minus = preg_match('/^\((.+)\)$/u', $text, $inside) ? '-' : '';      // (1,500) is how bookkeepers write -1,500
        $money = self::money();

        if (preg_match('/^(-?) ?'.$money.' ?(-?)(\d[\d,. ]*?) ?'.$money.'$/u', $inside[1] ?? $text, $found)
            // only where the marks can be nothing else than thousands: 1,50 or 1.500,00 could be another number
            && preg_match('/^(\d+|\d{1,3}(,\d{3})+|\d{1,2}(,\d{2})+,\d{3}|\d{1,3}( \d{3})+)(\.\d+)?$/', $found[3])
            && strlen($minus .= $found[1].$found[2]) < 2) {
            return $minus.str_replace([',', ' '], '', $found[3]);
        }

        return null;
    }

    /** What may stand beside an amount: any sign of a currency, or one of the codes. "JAN 2025" is not 2025. */
    private static function money(): string
    {
        static $codes = null, $pattern = '';

        if ($codes !== $now = (array) config('sheetload.currencies')) {
            [$codes, $pattern] = [$now, '(?:'.implode('|', ['\p{Sc}', ...array_map(fn (string $code) => preg_quote($code, '/'), $now)]).')?'];
        }

        return $pattern;
    }

    /** A plain number in a text as a number, unless digits would be lost. */
    public static function small(string $number): int|float|string
    {
        $digits = trim(preg_replace('/e.*$/i', '', $number), " +-0\n\r\t");
        $digits = str_contains($number, '.') ? rtrim($digits, '0.') : $digits;

        return strlen(str_replace('.', '', $digits)) > 15 ? $number : $number + 0;
    }
}
