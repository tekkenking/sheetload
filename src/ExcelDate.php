<?php

namespace Tekkenking\Sheetload;

use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Excel stores a date as the number of days since 30 December 1899, and that number is what a row holds. A date
 * typed as text arrives as text. This reads both.
 *
 * Any number is some date: 2025 would be 17 July 1905, and 20250331 a day in the year 57343. So only dates of our time
 * are believed.
 */
class ExcelDate
{
    public const FROM = '1910-01-01';
    public const TO = '2100-12-31';

    /** @param  string  ...$formats  formats accepted for dates typed as text, e.g. 'd/m/Y' */
    public static function parse(mixed $value, string ...$formats): ?CarbonImmutable
    {
        return self::parseBetween(self::FROM, self::TO, $value, ...$formats);
    }

    /**
     * The same with your own first and last day, both included.
     *
     * @param  string  $from  e.g. '1850-01-01'
     * @param  string  $to  e.g. '2025-12-31'
     */
    public static function parseBetween(string $from, string $to, mixed $value, string ...$formats): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        $outside = false;

        if (is_int($value) || is_float($value)) {
            if ($value >= self::day($from) && $value < self::day($to) + 1) {
                return CarbonImmutable::create(1899, 12, 30, 0, 0, 0)->addDays((int) floor($value))
                    ->addSeconds((int) round(($value - floor($value)) * 86400));
            }
            $outside = true;
        }

        foreach ($outside ? [] : $formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, trim((string) $value));
            // 31/02/2026 is "read" by PHP as 3 March, with a warning: not a date
            if ($date && ! (DateTimeImmutable::getLastErrors()['warning_count'] ?? 0)) {
                // and 09/12/25 as the year 25
                if ($date->format('Y-m-d') >= $from && $date->format('Y-m-d') <= $to) {
                    return CarbonImmutable::instance($date);
                }
                $outside = true;
            }
        }

        throw new SheetloadException('"'.$value.'" is not a date'.($outside ? ' between '.$from.' and '.$to : ($formats ? ' ('.implode(' or ', $formats).')' : '')).'.');
    }

    /** The number Excel has for a day. */
    private static function day(string $date): int
    {
        static $days = [];

        return $days[$date] ??= (int) (new DateTimeImmutable('1899-12-30 UTC'))->diff(new DateTimeImmutable($date.' UTC'))->format('%r%a');
    }
}
