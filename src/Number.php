<?php

namespace Tekkenking\Sheetload;

use Illuminate\Support\Str;

/** Reads amounts as people write them: "1,500", "₦1,500.00", "NGN 1 500", "(1,500)". */
class Number
{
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

        $text = preg_replace('/\s+/u', ' ', Str::trim(mb_scrub($text, 'UTF-8')));
        $minus = preg_match('/^\((.+)\)$/u', $text, $inside) ? '-' : '';      // (1,500) is how bookkeepers write -1,500
        $money = '(?:\p{Sc}|[A-Z]{3})?';

        if (preg_match('/^(-?) ?'.$money.' ?(-?)(\d[\d,. ]*?) ?'.$money.'$/u', $inside[1] ?? $text, $found)
            // only where the marks can be nothing else than thousands: 1,50 or 1.500,00 could be another number
            && preg_match('/^(\d+|\d{1,3}(,\d{3})+|\d{1,2}(,\d{2})+,\d{3}|\d{1,3}( \d{3})+)(\.\d+)?$/', $found[3])
            && strlen($minus .= $found[1].$found[2]) < 2) {
            return $minus.str_replace([',', ' '], '', $found[3]);
        }

        return null;
    }

    /** A plain number in a text as a number, unless digits would be lost. */
    public static function small(string $number): int|float|string
    {
        $digits = trim(preg_replace('/e.*$/i', '', $number), " +-0\n\r\t");
        $digits = str_contains($number, '.') ? rtrim($digits, '0.') : $digits;

        return strlen(str_replace('.', '', $digits)) > 15 ? $number : $number + 0;
    }
}
