<?php

namespace Tekkenking\Sheetload;

use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Excel stores a date as the number of days since 30 December 1899, and that number is what a row holds. A date
 * typed as text arrives as text. This reads both.
 */
class ExcelDate
{
    /** @param  string  ...$formats  formats accepted for dates typed as text, e.g. 'd/m/Y' */
    public static function parse(mixed $value, string ...$formats): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return CarbonImmutable::create(1899, 12, 30, 0, 0, 0)->addDays((int) floor($value))
                ->addSeconds((int) round(($value - floor($value)) * 86400));
        }

        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, trim((string) $value));
            // 31/02/2026 is "read" by PHP as 3 March, with a warning: not a date
            if ($date && ! (DateTimeImmutable::getLastErrors()['warning_count'] ?? 0)) {
                return CarbonImmutable::instance($date);
            }
        }

        throw new SheetloadException('"'.$value.'" is not a date'.($formats ? ' ('.implode(' or ', $formats).')' : '').'.');
    }
}
