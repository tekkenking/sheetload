<?php

namespace Tekkenking\Sheetload;

use Generator;

interface Reader
{
    /**
     * Each sheet in its order. Values are as stored: text, number, true or false, or null.
     *
     * @return Generator<string, Generator<int, array<int, mixed>>> sheet name ('' where there are no sheets) => row number => column (from 1) => value
     */
    public function sheets(): Generator;
}
