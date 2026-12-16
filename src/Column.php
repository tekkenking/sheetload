<?php

namespace Tekkenking\Sheetload;

class Column
{
    /** Column 28 is "AB". */
    public static function letters(int $column): string
    {
        for ($letters = ''; $column > 0; $column = intdiv($column - 1, 26)) {
            $letters = chr(65 + ($column - 1) % 26).$letters;
        }

        return $letters;
    }
}
