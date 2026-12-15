<?php

namespace Tekkenking\Sheetload;

/** What to do about rows with problems. */
enum OnBadRow
{
    /** Stop at the first one. The blocks before it stay saved. */
    case Stop;

    /** Check the whole file first, and load it only if every row is good. */
    case Refuse;

    /** Check the whole file first, then load the good rows and leave out the bad ones. */
    case Skip;
}
