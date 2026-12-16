<?php

namespace Tekkenking\Sheetload;

use Generator;

interface Reader
{
    /** Why a workbook with the other way of counting days is refused: a number in a cell does not say whether it is a date. */
    public const FROM_1904 = 'This workbook counts its dates from 1904, so each would be loaded 1,462 days too early. In Excel, turn off "Use 1904 date system" '
        .'(Windows: File, Options, Advanced. Mac: Settings, Calculation). All its dates then move back by 1,462 days: add 1462 to each, and send the file again.';

    /**
     * Each sheet in its order. Values are as stored: text, number, true or false, null, or MissingResult.
     *
     * @return Generator<string, Generator<int, array<int, mixed>>> sheet name ('' where there are no sheets) => row number => column (from 1) => value
     */
    public function sheets(): Generator;
}
