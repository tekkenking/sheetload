<?php

namespace Tekkenking\Sheetload;

/** What a reader gives for a cell whose value the file does not hold. */
enum MissingResult
{
    /** The program that wrote the file left it to Excel to work the formula out. */
    case Formula;
}
